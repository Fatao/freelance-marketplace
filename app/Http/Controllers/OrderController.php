<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Category;
use App\Models\Skill;
use App\Models\OrderStatusHistory;
use App\Models\OrderWork;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    private const PUBLIC_PER_PAGE = 12;
    private const MY_ORDERS_PER_PAGE = 15;
    private const EDITABLE_STATUSES = ['draft', 'rejected'];
    private const SORTABLE_COLUMNS = ['published_at', 'budget_min', 'budget_max', 'deadline'];

    public function index(Request $request)
    {
        $query = Order::with(['client.clientProfile', 'category', 'skills'])
            ->where('status', 'published');

        $this->applyFilters($query, $request);
        $this->applySorting($query, $request);

        $orders = $query->paginate(self::PUBLIC_PER_PAGE)->withQueryString();

        return view('orders.index', ['orders' => $orders] + $this->formOptions());
    }

    public function show(Order $order)
    {
        abort_if(!$order->isPublished() && auth()->id() !== $order->client_id, 403);

        $order->load(['client.clientProfile', 'category', 'skills', 'applications.freelancer']);
        $userApplication = null;

        if (auth()->check() && auth()->user()->isFreelancer()) {
            $userApplication = $order->applications()
                ->where('freelancer_id', auth()->id())
                ->first();
        }

        return view('orders.show', compact('order', 'userApplication'));
    }

    public function myOrders()
    {
        $orders = Order::where('client_id', Auth::id())
            ->withCount('applications')
            ->with('category')
            ->orderByDesc('created_at')
            ->paginate(self::MY_ORDERS_PER_PAGE);

        return view('orders.my', compact('orders'));
    }

    public function create()
    {
        $order = new Order();
        return view('orders.create', $this->formOptions() + ['order' => $order]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->orderRules());

        $order = Order::create(array_merge($data, [
            'client_id' => Auth::id(),
            'status'    => 'draft',
        ]));

        if (!empty($data['skills'])) {
            $order->skills()->attach($data['skills']);
        }

        return redirect()->route('orders.my')
            ->with('success', 'Заказ создан как черновик.');
    }

    public function edit(Order $order)
    {
        $this->authorizeOwner($order);
        $this->abortUnlessEditable($order);

        return view('orders.edit', $this->formOptions() + ['order' => $order]);
    }

    public function update(Request $request, Order $order)
    {
        $this->authorizeOwner($order);

        $data = $request->validate($this->orderRules());

        $order->update($data);
        $order->skills()->sync($data['skills'] ?? []);

        return redirect()->route('orders.my')->with('success', 'Заказ обновлён.');
    }

    public function destroy(Order $order)
    {
        $this->authorizeOwner($order);
        $this->abortUnlessEditable($order);
        $order->delete();
        return redirect()->route('orders.my')->with('success', 'Заказ удалён.');
    }

    public function submitForModeration(Order $order)
    {
        $this->authorizeOwner($order);
        $this->abortUnlessEditable($order);

        $old = $order->status;
        $order->update(['status' => 'on_moderation']);

        $this->recordStatusChange($order, $old, 'on_moderation', 'Отправлен на модерацию');

        return redirect()->route('orders.my')->with('success', 'Заказ отправлен на модерацию.');
    }

    public function cancel(Order $order)
    {
        $this->authorizeOwner($order);

        $old = $order->status;
        $order->update(['status' => 'cancelled']);

        $this->recordStatusChange($order, $old, 'cancelled');

        return redirect()->route('orders.my')->with('success', 'Заказ отменён.');
    }

    public function updateWorkStatus(Request $request, Order $order)
    {
        $request->validate(['status' => 'required|in:in_progress,on_review,needs_revision,completed,cancelled']);

        $work = $order->work;
        abort_if(!$work, 404);

        $isClient     = Auth::id() === $order->client_id;
        $isFreelancer = Auth::id() === $work->freelancer_id;
        abort_if(!$isClient && !$isFreelancer, 403);

        $work->update(['status' => $request->status]);

        if ($request->status === 'completed') {
            $order->update(['status' => 'completed']);
            $this->recordStatusChange($order, 'in_progress', 'completed');
        }

        return back()->with('success', 'Статус обновлён.');
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        // Filters
        if ($request->filled('category')) {
            $query->where('category_id', $request->category);
        }
        if ($request->filled('keywords')) {
            $query->where(function ($q) use ($request) {
                $q->where('title', 'like', '%' . $request->keywords . '%')
                  ->orWhere('description', 'like', '%' . $request->keywords . '%');
            });
        }
        if ($request->filled('budget_min')) {
            $query->where('budget_max', '>=', $request->budget_min);
        }
        if ($request->filled('budget_max')) {
            $query->where('budget_min', '<=', $request->budget_max);
        }
        if ($request->filled('payment_format')) {
            $query->where('payment_format', $request->payment_format);
        }
        if ($request->filled('deadline_to')) {
            $query->whereDate('deadline', '<=', $request->deadline_to);
        }
        if ($request->filled('skills')) {
            $query->whereHas('skills', fn($q) => $q->whereIn('skills.id', $request->skills));
        }
    }

    private function applySorting(Builder $query, Request $request): void
    {
        // Sort
        $sort = $request->get('sort', 'published_at');
        $dir  = $request->get('dir', 'desc');
        if (in_array($sort, self::SORTABLE_COLUMNS)) {
            $query->orderBy($sort, $dir === 'asc' ? 'asc' : 'desc');
        }
    }

    private function formOptions(): array
    {
        return [
            'categories' => Category::where('is_active', true)->get(),
            'skills'     => Skill::orderBy('name')->get(),
        ];
    }

    private function orderRules(): array
    {
        return [
            'title'          => 'required|string|max:255',
            'description'    => 'required|string|min:50',
            'category_id'    => 'nullable|exists:categories,id',
            'budget_min'     => 'nullable|numeric|min:0',
            'budget_max'     => 'nullable|numeric|gte:budget_min',
            'payment_format' => 'required|in:fixed,hourly,negotiable',
            'deadline'       => 'nullable|date|after:today',
            'links'          => 'nullable|string',
            'skills'         => 'nullable|array',
            'skills.*'       => 'exists:skills,id',
        ];
    }

    private function authorizeOwner(Order $order): void
    {
        abort_if($order->client_id !== Auth::id(), 403);
    }

    private function abortUnlessEditable(Order $order): void
    {
        abort_if(!in_array($order->status, self::EDITABLE_STATUSES), 403);
    }

    private function recordStatusChange(Order $order, string $oldStatus, string $newStatus, ?string $comment = null): void
    {
        OrderStatusHistory::create(array_filter([
            'order_id'   => $order->id,
            'changed_by' => Auth::id(),
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'comment'    => $comment,
        ], fn($value) => $value !== null));
    }
}