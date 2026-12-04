<?php

namespace App\Services;

class CrawlStats
{
    public int $found = 0;
    public int $created = 0;
    public int $updated = 0;
    public int $archived = 0;
    public int $errors = 0;
    private array $errorDetails = [];

    public function addError(string $message): void
    {
        $this->errors++;
        $this->errorDetails[] = $message;
    }

    public function toLogAttributes(): array
    {
        return [
            'found'         => $this->found,
            'created'       => $this->created,
            'updated'       => $this->updated,
            'archived'      => $this->archived,
            'errors'        => $this->errors,
            'error_details' => implode("\n", $this->errorDetails),
        ];
    }
}