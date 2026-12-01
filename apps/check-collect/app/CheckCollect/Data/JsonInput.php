<?php

namespace App\CheckCollect\Data;

use App\Support\CanonicalJson;
use InvalidArgumentException;
use SensitiveParameter;
use stdClass;

/**
 * Read a validated JSON token stream while member names are still visible.
 * PHP's object decoder would otherwise discard duplicate keys.
 */
final class JsonInput
{
    private int $offset = 0;

    private function __construct(
        #[SensitiveParameter]
        private readonly string $raw,
    ) {}

    public static function parse(#[SensitiveParameter] string $raw): mixed
    {
        if (strlen($raw) > 1_048_576 || !json_validate($raw)) {
            Input::invalid('body');
        }
        $value = new self($raw)->value();
        try {
            CanonicalJson::encode($value);
        } catch (InvalidArgumentException) {
            Input::invalid('body');
        }

        return $value;
    }

    private function value(): mixed
    {
        return match ($this->next()) {
            '{' => $this->object(),
            '[' => $this->list(),
            '"' => $this->string(),
            default => $this->literal(),
        };
    }

    private function next(): string
    {
        $this->offset += strspn($this->raw, " \t\r\n", $this->offset);

        return $this->raw[$this->offset];
    }

    private function object(): stdClass
    {
        $this->offset++;
        $entries = [];
        while ($this->next() !== '}') {
            $name = $this->string();
            if (array_key_exists($name, $entries)) {
                Input::invalid('body');
            }
            $this->next();
            $this->offset++;
            $entries[$name] = $this->value();
            if ($this->next() === ',') {
                $this->offset++;
            }
        }
        $this->offset++;

        return (object) $entries;
    }

    /** @return list<mixed> */
    private function list(): array
    {
        $this->offset++;
        $entries = [];
        while ($this->next() !== ']') {
            $entries[] = $this->value();
            if ($this->next() === ',') {
                $this->offset++;
            }
        }
        $this->offset++;

        return $entries;
    }

    private function string(): string
    {
        $start = $this->offset++;
        while (true) {
            $this->offset += strcspn($this->raw, '"\\', $this->offset);
            if ($this->raw[$this->offset] === '"') {
                break;
            }
            $this->offset += 2;
        }

        return $this->decode($start);
    }

    private function literal(): mixed
    {
        $start = $this->offset;
        $this->offset += strcspn($this->raw, " \t\r\n,]}", $this->offset);
        $value = json_decode(substr($this->raw, $start, $this->offset - $start), flags: JSON_THROW_ON_ERROR);

        return $value;
    }

    private function decode(int $start): string
    {
        $this->offset++;

        return json_decode(substr($this->raw, $start, $this->offset - $start), flags: JSON_THROW_ON_ERROR);
    }
}
