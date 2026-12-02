<?php
declare(strict_types=1);

namespace App\Core;

/** Lecture et validation des entrées. */
final class Request
{
    private const MAX_BODY = 1048576; // 1 Mo

    private static ?array $body = null;
    private static ?string $requestId = null;

    /** Réinitialise le cache du corps (tests, et jamais nécessaire en production : une requête par processus). */
    public static function reset(): void
    {
        self::$body = null;
        self::$requestId = null;
    }

    /** Identifiant de corrélation UUIDv4 généré une fois par requête. */
    public static function requestId(): string
    {
        if (self::$requestId !== null) return self::$requestId;
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return self::$requestId = sprintf('%s-%s-%s-%s-%s',
            substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4),
            substr($hex, 16, 4), substr($hex, 20, 12));
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public static function clientIp(): string
    {
        // Sur Vercel, x-real-ip est posé par la plateforme (non falsifiable par le client).
        if (Config::get('VERCEL') !== null && !empty($_SERVER['HTTP_X_REAL_IP'])) {
            return $_SERVER['HTTP_X_REAL_IP'];
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /** Corps JSON ou formulaire. */
    public static function body(): array
    {
        if (self::$body !== null) return self::$body;
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY) {
            throw new HttpError(413, 'payload_too_large', 'Requête trop volumineuse (1 Mo maximum).');
        }
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY);
            $data = json_decode($raw, true);
            if (!is_array($data)) throw new HttpError(400, 'invalid_json', 'Corps JSON invalide.');
            return self::$body = $data;
        }
        return self::$body = $_POST;
    }

    private static function raw(string $name): string
    {
        $source = self::method() === 'GET' ? $_GET : self::body() + $_GET;
        $value = $source[$name] ?? '';
        return is_scalar($value) ? trim((string) $value) : '';
    }

    public static function string(string $name, int $max = 150, bool $required = false): ?string
    {
        $value = self::raw($name);
        if ($value === '') {
            if ($required) self::fail("Le champ « $name » est obligatoire.");
            return null;
        }
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max
            || preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', $value)) {
            self::fail("Le champ « $name » est invalide.");
        }
        return $value;
    }

    /** Booléen : true/false, 1/0, on/off, yes/no, oui/non (insensible à la casse). Absent → $default. */
    public static function bool(string $name, bool $default = false): bool
    {
        $value = strtolower(self::raw($name));
        if ($value === '') return $default;
        return match ($value) {
            '1', 'true', 'on', 'yes', 'oui' => true,
            '0', 'false', 'off', 'no', 'non' => false,
            default => self::fail("Le champ « $name » doit être un booléen."),
        };
    }

    /**
     * Valeur d'une énumération PHP (BackedEnum). Absent → $default (null autorisé si non obligatoire).
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    public static function enum(string $name, string $enum, ?\BackedEnum $default = null): ?\BackedEnum
    {
        $value = self::raw($name);
        if ($value === '') return $default;
        $case = $enum::tryFrom($value);
        if ($case === null) self::fail("Valeur inconnue pour « $name ».");
        return $case;
    }

    public static function int(string $name, int $default, int $min, int $max): int
    {
        $value = self::raw($name);
        if ($value === '') return $default;
        if (!preg_match('/^\d{1,9}$/', $value)) self::fail("Le champ « $name » doit être un entier.");
        return max($min, min($max, (int) $value));
    }

    public static function float(string $name, float $min, float $max): ?float
    {
        $value = str_replace(',', '.', self::raw($name));
        if ($value === '') return null;
        if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            self::fail("Le champ « $name » est hors limites.");
        }
        return (float) $value;
    }

    public static function date(string $name, string $format, string $default): string
    {
        $value = self::raw($name);
        if ($value === '') return $default;
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        if (!$date || $date->format($format) !== $value) self::fail("Format invalide pour « $name ».");
        return $value;
    }

    private static function fail(string $message): never
    {
        throw new HttpError(422, 'invalid_input', $message);
    }
}
