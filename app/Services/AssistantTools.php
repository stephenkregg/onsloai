<?php

declare(strict_types=1);

namespace App\Services;

/** A set of actions the Assistant AI may call. Each implementation checks permissions on the server. */
interface AssistantTools
{
    /** Tool definitions sent to Claude. */
    public function definitions(): array;

    /** Runs one tool call and returns text for the AI. */
    public function run(string $name, array $input): string;

    /** @return list<int> pending action ids created during this reply */
    public function pendingActions(): array;
}
