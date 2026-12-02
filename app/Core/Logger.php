<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Journal structuré : une ligne JSON par événement, écrite via error_log()
 * (stderr en local, journaux d'exécution sur Vercel).
 * Les clés sensibles (mot de passe, jeton, secret, cookie, autorisation) sont masquées.
 */
final class Logger
{
    private const SENSITIVE = '/pass|token|secret|authorization|cookie|csrf/i';

    /** @var null|callable(string):void */
    private static $sink = null;

    /** Redirige la sortie (tests). Sans argument : retour à error_log(). */
    public static function setSink(?callable $sink): void
    {
        self::$sink = $sink;
    }

    public static function info(string $event, array $context = []): void
    {
        self::write('info', $event, $context);
    }

    public static function warning(string $event, array $context = []): void
    {
        self::write('warning', $event, $context);
    }

    public static function error(string $event, array $context = []): void
    {
        self::write('error', $event, $context);
    }

    public static function write(string $level, string $event, array $context = []): void
    {
        $record = ['ts' => gmdate('c'), 'level' => $level, 'event' => $event]
            + ['request_id' => Request::requestId()]
            + self::redact($context);
        $line = (string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (self::$sink !== null) {
            (self::$sink)($line);
            return;
        }
        error_log($line);
    }

    private static function redact(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key) === 1) {
                $out[$key] = '[masqué]';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value);
            } elseif ($value instanceof \Throwable) {
                $out[$key] = $value::class . ': ' . $value->getMessage();
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
