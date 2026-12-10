<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Receives browser CSP and Reporting API violation telemetry in report-only
 * mode, stripping query strings and fragments before logging so tokens or PII
 * in URLs never enter application logs.
 */
class CspReportController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 16384;

    public function __invoke(Request $request): Response
    {
        $raw = (string) $request->getContent();

        if ($raw === '' || strlen($raw) > self::MAX_PAYLOAD_BYTES) {
            return response()->noContent();
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return response()->noContent();
        }

        foreach ($this->extractReports($decoded) as $report) {
            Log::info('CSP violation report', $report);
        }

        return response()->noContent();
    }

    /**
     * Normalize both Reporting API batch payloads (`application/reports+json`)
     * and legacy CSP payloads (`application/csp-report`) into sanitized log
     * entries.
     *
     * @param  array<mixed>  $decoded
     * @return list<array<string, string|null>>
     */
    private function extractReports(array $decoded): array
    {
        // Legacy format: {"csp-report": {...}}
        if (isset($decoded['csp-report']) && is_array($decoded['csp-report'])) {
            $body = $decoded['csp-report'];

            return [[
                'type' => 'csp-violation',
                'disposition' => $this->stringOrNull($body['disposition'] ?? null),
                'directive' => $this->stringOrNull($body['effective-directive'] ?? $body['violated-directive'] ?? null),
                'document_url' => $this->sanitizeUrl($body['document-uri'] ?? null),
                'blocked_url' => $this->sanitizeUrl($body['blocked-uri'] ?? null),
                'sample' => $this->truncateSample($body['script-sample'] ?? null),
            ]];
        }

        // Reporting API batch format: [{"type": "csp-violation", "url": "...", "body": {...}}, ...]
        if (! array_is_list($decoded)) {
            return [];
        }

        $reports = [];

        foreach (array_slice($decoded, 0, 10) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $body = is_array($entry['body'] ?? null) ? $entry['body'] : [];

            $reports[] = [
                'type' => $this->stringOrNull($entry['type'] ?? 'report'),
                'disposition' => $this->stringOrNull($body['disposition'] ?? null),
                'directive' => $this->stringOrNull($body['effectiveDirective'] ?? $body['violatedDirective'] ?? null),
                'document_url' => $this->sanitizeUrl($body['documentURL'] ?? $entry['url'] ?? null),
                'blocked_url' => $this->sanitizeUrl($body['blockedURL'] ?? null),
                'sample' => $this->truncateSample($body['sample'] ?? null),
            ];
        }

        return $reports;
    }

    /**
     * Drop query strings and fragments so signed URLs, search terms, or tokens
     * are never persisted in logs.
     */
    private function sanitizeUrl(mixed $value): ?string
    {
        $url = $this->stringOrNull($value);

        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return Str::limit($url, 120, '');
        }

        if (! isset($parts['scheme']) && ! isset($parts['host'])) {
            return Str::limit(explode('?', explode('#', $url, 2)[0], 2)[0], 120, '');
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';

        return Str::limit($scheme.$host.$port.$path, 200, '');
    }

    private function truncateSample(mixed $value): ?string
    {
        $sample = $this->stringOrNull($value);

        return $sample !== null ? Str::limit($sample, 80, '') : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
