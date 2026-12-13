<?php

namespace App\Services\Update;

use App\Support\Semver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** Looks up GitHub releases and compares them with the installed version. Never throws: errors become a result. */
class UpdateChecker
{
    public const CACHE_TTL = 900;          // 15 minutes
    public const ERROR_TTL = 60;           // failures are remembered briefly so the page stays fast
    private const KEY = 'signage.update.latest';
    private const HISTORY_KEY = 'signage.update.history';
    private const NOW_LIMIT = 'signage.update.check-now';

    /** Why the last request could not connect (never contains the token). */
    private ?string $connectError = null;

    public function installed(): string
    {
        return (string) config('signage.version');
    }

    /**
     * @return array{status:string,installed:string,latest:?string,release:?array,error:?string,message:?string,checked_at:?string,rate_limited:bool}
     */
    public function check(bool $fresh = false, bool $limit = true): array
    {
        $rateLimited = false;
        if ($fresh) {
            if ($limit && RateLimiter::tooManyAttempts(self::NOW_LIMIT, 1)) {
                $rateLimited = true;
                $fresh = false;
            } else {
                if ($limit) {
                    RateLimiter::hit(self::NOW_LIMIT, 60);
                }
                Cache::forget(self::KEY);
                Cache::forget(self::HISTORY_KEY);
            }
        }

        $result = Cache::get(self::KEY);
        if (! is_array($result)) {
            $result = $this->fetchLatest();
            Cache::put(self::KEY, $result, $result['status'] === 'error' ? self::ERROR_TTL : self::CACHE_TTL);
        }
        $result['rate_limited'] = $rateLimited;
        $result['installed'] = $this->installed();
        if ($result['latest'] !== null) {
            $result['status'] = Semver::compare($result['latest'], $result['installed']) > 0 ? 'update_available' : 'up_to_date';
        }

        return $result;
    }

    /** Last 10 published releases (tag, name, date, url). Empty list when GitHub cannot be reached. */
    public function history(): array
    {
        $cached = Cache::get(self::HISTORY_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        $r = $this->get('releases?per_page=10');
        $list = [];
        if ($r instanceof Response && $r->ok() && is_array($r->json())) {
            foreach ($r->json() as $rel) {
                if (! is_array($rel) || ! empty($rel['draft'])) {
                    continue;
                }
                $list[] = [
                    'tag' => (string) ($rel['tag_name'] ?? ''),
                    'name' => (string) ($rel['name'] ?? ''),
                    'published_at' => $rel['published_at'] ?? null,
                    'url' => (string) ($rel['html_url'] ?? ''),
                    'prerelease' => ! empty($rel['prerelease']),
                ];
            }
            Cache::put(self::HISTORY_KEY, $list, self::CACHE_TTL);
        }

        return $list;
    }

    private function fetchLatest(): array
    {
        $base = ['status' => 'error', 'installed' => $this->installed(), 'latest' => null, 'release' => null, 'error' => null, 'message' => null, 'checked_at' => now()->toIso8601String(), 'rate_limited' => false];

        $r = $this->get('releases/latest');
        if (! $r instanceof Response) {
            $ssl = $this->connectError !== null && (str_contains($this->connectError, 'cURL error 60') || str_contains($this->connectError, 'cURL error 77') || stripos($this->connectError, 'SSL certificate') !== false);

            return $ssl
                ? ['error' => 'ssl', 'message' => 'PHP cannot verify the TLS certificate (set SIGNAGE_CA_BUNDLE).'] + $base
                : ['error' => 'offline', 'message' => 'GitHub could not be reached. Check the internet connection of this server.'] + $base;
        }
        if ($r->status() === 404) {
            return ['error' => 'not_found', 'message' => 'The repository or its releases were not found ('.config('signage.update_repo').'). It may be private: set SIGNAGE_UPDATE_TOKEN.'] + $base;
        }
        if (in_array($r->status(), [403, 429], true)) {
            $limited = $r->header('X-RateLimit-Remaining') === '0' || $r->status() === 429 || str_contains(strtolower((string) $r->json('message')), 'rate limit');

            return ['error' => $limited ? 'rate_limited' : 'forbidden', 'message' => $limited ? 'GitHub rate limit reached. Try again later, or set SIGNAGE_UPDATE_TOKEN.' : 'GitHub refused the request (HTTP '.$r->status().').'] + $base;
        }
        if (! $r->ok() || ! is_array($r->json()) || ! isset($r->json()['tag_name'])) {
            return ['error' => 'http_error', 'message' => 'GitHub answered with an unexpected response (HTTP '.$r->status().').'] + $base;
        }

        $j = $r->json();
        $tag = (string) $j['tag_name'];
        if (! Semver::isValid($tag)) {
            return ['error' => 'bad_tag', 'message' => 'The latest release tag "'.$tag.'" is not a version number.'] + $base;
        }
        // The version file at the tag must equal the tag, or the update would never change the installed version.
        $tagVersion = $this->versionAtTag($tag);
        $assets = [];
        foreach ((array) ($j['assets'] ?? []) as $a) {
            $assets[] = ['name' => (string) ($a['name'] ?? ''), 'size' => (int) ($a['size'] ?? 0), 'url' => (string) ($a['browser_download_url'] ?? '')];
        }

        return [
            'status' => 'up_to_date',
            'tag_version' => $tagVersion,
            'broken' => $tagVersion !== null && $tagVersion !== ltrim($tag, 'v'),
            'latest' => Semver::normalize($tag),
            'release' => [
                'tag' => $tag,
                'name' => (string) ($j['name'] ?? $tag),
                'published_at' => $j['published_at'] ?? null,
                'body' => (string) ($j['body'] ?? ''),
                'url' => (string) ($j['html_url'] ?? ''),
                'assets' => $assets,
                'zipball_url' => (string) ($j['zipball_url'] ?? ''),
            ],
        ] + $base;
    }

    /** The content of web/VERSION at a release tag, or null when it cannot be read (then nothing is blocked). */
    private function versionAtTag(string $tag): ?string
    {
        $r = $this->get('contents/web/VERSION?ref='.rawurlencode($tag), 'application/vnd.github.raw+json');
        if (! $r instanceof Response || ! $r->ok()) {
            return null;
        }
        $v = trim($r->body());

        return preg_match('/^\d+\.\d+\.\d+([-.][0-9A-Za-z.]+)?$/', $v) ? $v : null;
    }

    /** @return Response|null null when GitHub cannot be reached */
    private function get(string $path, string $accept = 'application/vnd.github+json'): ?Response
    {
        $repo = trim((string) config('signage.update_repo'), '/');
        $this->connectError = null;
        try {
            $req = Http::withHeaders(['Accept' => $accept, 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => '1WAN-Signage-Updater'])
                ->timeout(5)->connectTimeout(5);
            if ($ca = config('signage.ca_bundle')) {
                $req = $req->withOptions(['verify' => (string) $ca]);
            }
            if ($token = config('signage.update_token')) {
                $req = $req->withToken((string) $token);
            }

            return $req->get('https://api.github.com/repos/'.$repo.'/'.$path);
        } catch (ConnectionException $e) {
            $this->connectError = $e->getMessage();

            return null;
        } catch (Throwable $e) {
            $this->connectError = $e->getMessage();

            return null;
        }
    }
}
