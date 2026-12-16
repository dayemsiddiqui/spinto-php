<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;
use Workflow\Serializers\Avro;

/** Only projected values reach the browser. Never resolve external payloads or hydrate application objects. */
final class Display
{
    private const SENSITIVE = '/password|passwd|passphrase|secret|token|authorization|credential|cookie|api.?key|private.?key|session|signature|card.?number|cvv|access.?key|webhook.?key/i';

    public static function text(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match(self::SENSITIVE, $text) || preg_match('~\bBearer\s+|\beyJ[\w-]+\.[\w-]+\.|://[^/\s]+:[^/\s]+@|\b(?:sk|rk)_(?:live|test)_|\bgh[pousr]_|-----BEGIN ~i', $text)) {
            return '[redacted]';
        }

        return Str::limit($text, 2048);
    }

    public static function values(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 10 || is_object($value) || (is_float($value) && !is_finite($value))) {
            return '[not displayed]';
        }
        if (!is_array($value)) {
            return is_string($value) ? self::text($value) : $value;
        }
        $safe = [];
        foreach (array_slice($value, 0, 100, true) as $key => $item) {
            $sensitive = preg_match(self::SENSITIVE, (string) $key)
                || in_array(strtolower((string) $key), array_map('strtolower', config('spinto.redact_keys')), true);
            $safe[$key] = $sensitive ? '[redacted]' : self::values($item, $depth + 1);
        }
        if (count($value) > 100) {
            $safe['…'] = '[truncated]';
        }

        return $safe;
    }

    /** Avoid loading the full contents of large or hidden payloads into PHP. */
    public static function selectPayloads(Builder $query, string ...$columns): Builder
    {
        $length = $query->getConnection()->getDriverName() === 'sqlsrv' ? 'LEN' : 'LENGTH';
        foreach ($columns as $column) {
            $field = $query->getQuery()->getGrammar()->wrap($column);
            $preview = config('spinto.show_payloads')
                ? "CASE WHEN $length($field) > 65536 THEN '[oversize]' ELSE $field END"
                : "CASE WHEN $field IS NULL THEN NULL ELSE '' END";
            $query->selectRaw("$preview AS $field");
        }

        return $query;
    }

    public static function payload(?string $blob, ?string $codec): ?array
    {
        if ($blob === null) {
            return null;
        }
        if (!config('spinto.show_payloads')) {
            return ['notice' => 'Payloads are hidden by the application.'];
        }
        if ($blob === '[oversize]' || strlen($blob) > 65536) {
            return ['notice' => 'Payload exceeds the 64 KiB preview limit.'];
        }
        try {
            if (($codec ?: 'avro') === 'avro' && Avro::payloadMetadata($blob)['diagnostic'] === null) {
                return ['value' => self::values(Avro::unserialize($blob))];
            }
        } catch (Throwable) {
            // Encoded bytes and decoder diagnostics may themselves contain sensitive data.
        }

        return ['notice' => 'Protected or unavailable payload.'];
    }
}
