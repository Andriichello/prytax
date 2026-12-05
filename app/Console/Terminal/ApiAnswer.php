<?php

namespace PryTax\Console\Terminal;

/**
 * Class ApiAnswer.
 *
 * The API's answer to the terminal's request (`TerminalApi`): its status, and its JSON (`data`, `message`, a 422's
 * `errors`; a server error's message only), or, when the answer is a file (an invoice's PDF), the file's name, type
 * and bytes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final readonly class ApiAnswer
{
    /**
     * ApiAnswer constructor.
     *
     * @param int $status
     * @param array<string, mixed>|null $body The answer's JSON, or null for a file or an answer without it.
     * @param array{name: string|null, type: string|null, bytes: string}|null $file
     */
    public function __construct(public int $status, public ?array $body = null, public ?array $file = null) {}

    /**
     * Determine whether the API did it (2xx).
     *
     * @return bool
     */
    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Get the answer's `data`, or null.
     *
     * @return mixed
     */
    public function data(): mixed
    {
        return $this->body['data'] ?? null;
    }

    /**
     * Get the answer's message, such as a refusal's (a locked period, a role without the permission), or null.
     *
     * @return string|null
     */
    public function message(): ?string
    {
        $message = $this->body['message'] ?? null;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * Get a 422's messages by field, or none.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        $errors = $this->body['errors'] ?? null;

        return is_array($errors) ? $errors : [];
    }
}
