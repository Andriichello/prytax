<?php

namespace PryTax\Services\Api;

use Core\Helpers\CurrentOrganization;
use Core\Models\AuditLog;
use Core\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use PryTax\Helpers\CurrentProfile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Class InProcessApi.
 *
 * A request to PryTax's own API (`/api/…`), handled in this process by the HTTP kernel (`app()->handle()`), as the API
 * handles the SPA's (routes, validation, policies, period locks, numbering, side effects), as a user (builds.md §7,
 * §8). What Claude's `ApiDispatcher` and the terminal's `TerminalApi` share: the request built (JSON, or a form with
 * uploads), named by its user agent, which the audit entries it makes carry (`metadata.user_agent`, as the API's
 * models record no request), and the process left as it was before it (the locale, the signed-in user and guard, the
 * current request, organization and ФОП); and what an answer is: a file (streamed, named, or not text), its name, its
 * bytes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Api
 */
final class InProcessApi
{
    /**
     * The user agent of the request being handled, which its audit entries carry, or null between requests.
     *
     * @var string|null
     */
    protected static ?string $agent = null;

    /**
     * Send a request to the API as the user, and get its response; the process is as it was before, whatever the
     * request changed or threw.
     *
     * @param User $user
     * @param string $method
     * @param string $path Under `/api/`, such as `profiles/1/invoices`.
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @param array<string, UploadedFile> $uploads The files to upload, by field: the body goes as a form then.
     * @param array<string, string> $headers Such as `Idempotency-Key`, `If-Unmodified-Since` or `Accept-Language`.
     * @param string $userAgent Who sends it, such as `PryTax Terminal`.
     *
     * @return Response
     */
    public function send(
        User $user,
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        array $uploads = [],
        array $headers = [],
        string $userAgent = 'PryTax',
    ): Response {
        $method = strtoupper($method);
        $server = [
            ...array_combine(
                array_map(fn (string $name) => 'HTTP_' . strtoupper(str_replace('-', '_', $name)), array_keys($headers)),
                array_values($headers),
            ),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => $userAgent,
            'REMOTE_ADDR' => '127.0.0.1',
        ];
        $uri = '/api/' . ltrim($path, '/') . ($method !== 'GET' && $query !== [] ? '?' . http_build_query($query) : '');

        // A body with files goes as a form, as the SPA's uploads do; without them, as JSON
        $request = $uploads !== []
            ? Request::create($uri, $method, $body ?? [], [], $uploads, $server)
            : Request::create($uri, $method, $method === 'GET' ? $query : [], [], [], [
                ...$server,
                ...($body === null ? [] : ['CONTENT_TYPE' => 'application/json']),
            ], $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $request->setUserResolver(fn () => $user);

        $locale = App::getLocale();
        $guard = Auth::getDefaultDriver();
        $previousUser = Auth::user();
        $previousRequest = app()->bound('request') ? app('request') : null;
        $organization = CurrentOrganization::id();
        $profile = CurrentProfile::id();

        // The guards are made afresh, so that none keeps the user of an earlier request
        Auth::forgetGuards();
        Auth::setUser($user);
        self::$agent = $userAgent;

        try {
            return app()->handle($request);
        } finally {
            self::$agent = null;
            Auth::forgetGuards();
            Auth::shouldUse($guard);

            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            }

            if ($previousRequest !== null) {
                app()->instance('request', $previousRequest);
                Facade::clearResolvedInstance('request');
            }

            CurrentOrganization::set($organization);
            CurrentProfile::set($profile);

            if (App::getLocale() !== $locale) {
                App::setLocale($locale);
            }
        }
    }

    /**
     * Tag an audit entry made while a request is handled with its user agent, so that a change made in the terminal
     * or by Claude is told from one made in the browser.
     *
     * @param AuditLog $entry
     *
     * @return void
     */
    public static function tag(AuditLog $entry): void
    {
        if (self::$agent !== null) {
            $entry->metadata = [...($entry->metadata ?? []), 'user_agent' => self::$agent];
        }
    }

    /**
     * Determine whether the answer is a file (a download, an invoice's PDF): streamed, named, or not text, whose bytes
     * would be empty or garbled as JSON.
     *
     * @param Response $response
     *
     * @return bool
     */
    public static function isFile(Response $response): bool
    {
        return $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->headers->has('Content-Disposition')
            || !mb_check_encoding((string) $response->getContent(), 'UTF-8');
    }

    /**
     * Get the file's name, as its `Content-Disposition` gives it (`filename*` first), or null.
     *
     * @param Response $response
     *
     * @return string|null
     */
    public static function fileNameOf(Response $response): ?string
    {
        $disposition = HeaderUtils::combine(HeaderUtils::split((string) $response->headers->get('Content-Disposition'), ';='));
        $encoded = is_string($disposition['filename*'] ?? null) ? preg_replace("#^[\w-]+'[\w-]*'#", '', $disposition['filename*']) : null;

        return $encoded !== null ? rawurldecode($encoded) : (is_string($disposition['filename'] ?? null) ? $disposition['filename'] : null);
    }

    /**
     * Get the file's size by its headers, or null when only reading it would tell (streamed).
     *
     * @param Response $response
     *
     * @return int|null
     */
    public static function fileSizeOf(Response $response): ?int
    {
        return match (true) {
            $response->headers->has('Content-Length') => (int) $response->headers->get('Content-Length'),
            $response instanceof BinaryFileResponse => (int) $response->getFile()->getSize(),
            $response instanceof StreamedResponse => null,
            default => strlen((string) $response->getContent()),
        };
    }

    /**
     * Get the answer's bytes: a streamed one's as its callback writes them, a file's from its file, or its content.
     *
     * @param Response $response
     *
     * @return string
     */
    public static function bytesOf(Response $response): string
    {
        if ($response instanceof BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        if ($response instanceof StreamedResponse) {
            ob_start();

            try {
                $response->sendContent();
            } finally {
                $bytes = (string) ob_get_clean();
            }

            return $bytes;
        }

        return (string) $response->getContent();
    }
}
