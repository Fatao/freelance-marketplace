<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_can_create_an_order_with_valid_data(): void
    {
        $client = $this->createClient();
        $category = Category::create([
            'name' => 'Development',
            'slug' => 'development',
        ]);
        $skill = Skill::create([
            'name' => 'PHP',
            'slug' => 'php',
        ]);

        $response = $this->actingAs($client)->post(
            route('orders.store'),
            $this->validOrderData([
                'category_id' => $category->id,
                'skills' => [$skill->id],
            ])
        );

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('orders.my'));

        $this->assertDatabaseHas('orders', [
            'client_id' => $client->id,
            'title' => 'Build a marketplace feature',
            'status' => 'draft',
        ]);

        $this->assertDatabaseHas('order_skills', [
            'skill_id' => $skill->id,
        ]);
    }

    public function test_client_can_update_an_order_with_valid_data(): void
    {
        $client = $this->createClient();
        $order = $this->createOrder($client);

        $response = $this->actingAs($client)->put(
            route('orders.update', $order),
            $this->validOrderData([
                'title' => 'Updated marketplace feature',
            ])
        );

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('orders.my'));

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'title' => 'Updated marketplace feature',
        ]);
    }

    public function test_order_title_is_required_when_creating(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'title' => '',
            ]));

        $response->assertSessionHasErrors('title');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_description_must_be_at_least_fifty_characters(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'description' => str_repeat('x', 49),
            ]));

        $response->assertSessionHasErrors('description');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_description_at_the_minimum_length_is_accepted(): void
    {
        $description = str_repeat('x', 50);

        $response = $this->actingAs($this->createClient())
            ->post(route('orders.store'), $this->validOrderData([
                'description' => $description,
            ]));

        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('orders', [
            'description' => $description,
        ]);
    }

    public function test_minimum_budget_must_be_numeric_and_non_negative(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'budget_min' => 'not-a-number',
            ]));

        $response->assertSessionHasErrors('budget_min');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_minimum_budget_cannot_be_negative(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'budget_min' => -1,
            ]));

        $response->assertSessionHasErrors('budget_min');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_maximum_budget_must_not_be_less_than_minimum_budget(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'budget_min' => 500,
                'budget_max' => 400,
            ]));

        $response->assertSessionHasErrors('budget_max');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_update_rejects_an_invalid_budget_without_changing_the_order(): void
    {
        $client = $this->createClient();
        $order = $this->createOrder($client);

        $response = $this->actingAs($client)
            ->from(route('orders.edit', $order))
            ->put(route('orders.update', $order), $this->validOrderData([
                'title' => 'Should not be saved',
                'budget_min' => 500,
                'budget_max' => 400,
            ]));

        $response->assertSessionHasErrors('budget_max');
        $this->assertSame(
            'Build a marketplace feature',
            $order->fresh()->title
        );
    }

    public function test_payment_format_must_be_supported(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'payment_format' => 'crypto',
            ]));

        $response->assertSessionHasErrors('payment_format');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_deadline_must_be_after_today(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'deadline' => today()->toDateString(),
            ]));

        $response->assertSessionHasErrors('deadline');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_category_and_skills_must_exist(): void
    {
        $response = $this->actingAs($this->createClient())
            ->from('/orders/create')
            ->post(route('orders.store'), $this->validOrderData([
                'category_id' => 999,
                'skills' => [999],
            ]));

        $response->assertSessionHasErrors([
            'category_id',
            'skills.0',
        ]);
        $this->assertDatabaseCount('orders', 0);
    }

    private function createClient(): User
    {
        return User::factory()->create([
            'role' => 'client',
        ]);
    }

    private function createOrder(User $client): Order
    {
        return Order::create(array_merge(
            $this->validOrderData(),
            [
                'client_id' => $client->id,
                'status' => 'draft',
            ]
        ));
    }

    private function validOrderData(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Build a marketplace feature',
            'description' =>
                'Create and test a useful marketplace feature for our freelance platform.',
            'payment_format' => 'fixed',
            'budget_min' => null,
            'budget_max' => null,
            'deadline' => null,
            'links' => null,
        ], $overrides);
    }
}
