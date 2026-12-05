<?php

namespace PryTax\Console\Terminal;

use Core\Models\User;
use Illuminate\Support\Facades\App;
use PryTax\Services\Api\InProcessApi;

/**
 * Class TerminalApi.
 *
 * The terminal's request to PryTax's own API, in-process (builds.md §8): through `InProcessApi`, as the acting user,
 * named `PryTax Terminal` (its audit entries carry it), in the session's language (`Accept-Language`, the locale set
 * now), so that validation, policies, period locks, numbering and the audit are the API's. Its answer is the JSON
 * (without a debug trace; a server error's message only), or a file's name, type and bytes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class TerminalApi
{
    /**
     * The user agent of the terminal's requests.
     *
     * @var string
     */
    public const string USER_AGENT = 'PryTax Terminal';

    /**
     * TerminalApi constructor.
     *
     * @param InProcessApi $api
     */
    public function __construct(protected InProcessApi $api) {}

    /**
     * Send a request to the API as the user, and get its answer.
     *
     * @param User $user
     * @param string $method
     * @param string $path Under `/api/`, such as `profiles/1/invoices`.
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers Such as `Idempotency-Key` or `If-Unmodified-Since`.
     *
     * @return ApiAnswer
     */
    public function call(User $user, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): ApiAnswer
    {
        $response = $this->api->send($user, $method, $path, $query, $body, [], ['Accept-Language' => App::getLocale(), ...$headers], self::USER_AGENT);
        $status = $response->getStatusCode();

        if (InProcessApi::isFile($response)) {
            return new ApiAnswer($status, file: [
                'name' => InProcessApi::fileNameOf($response),
                'type' => $response->headers->get('Content-Type'),
                'bytes' => InProcessApi::bytesOf($response),
            ]);
        }

        $body = json_decode((string) $response->getContent(), true);

        return new ApiAnswer($status, match (true) {
            !is_array($body) => null,
            $status >= 500 => ['message' => is_string($body['message'] ?? null) ? $body['message'] : 'Server error'],
            default => array_diff_key($body, array_flip(['exception', 'file', 'line', 'trace'])),
        });
    }
}
