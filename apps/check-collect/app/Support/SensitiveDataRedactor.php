<?php

namespace App\Support;

use Illuminate\Support\Str;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

final class SensitiveDataRedactor implements ProcessorInterface
{
    public const array CODES = ['E-SQL', 'E-PDO', 'E-FILESYSTEM', 'E-ZIP', 'E-VALIDATION', 'E-UNEXPECTED'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $record->message === 'exception' ? 'exception' : 'application',
            context: self::metadata($record->context),
            extra: [],
        );
    }

    /** @param array<array-key, mixed> $context
     * @return array<string, string>
     */
    public static function metadata(array $context): array
    {
        $id = $context['error_id'] ?? null;
        $class = $context['class'] ?? null;
        $code = $context['code'] ?? null;

        if (
            !is_string($id)
            || !Str::isUlid($id)
            || !is_string($class)
            || !is_a($class, Throwable::class, true)
            || str_contains($class, '@')
            || !is_string($code)
            || !in_array($code, self::CODES, true)
        ) {
            return [];
        }

        return ['error_id' => $id, 'class' => $class, 'code' => $code];
    }
}
