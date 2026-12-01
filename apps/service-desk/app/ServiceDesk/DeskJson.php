<?php

namespace App\ServiceDesk;

use Illuminate\Http\Request;
use JsonException;
use stdClass;

/** Decode the raw body without Laravel's form normalization or lost object/list types. */
final class DeskJson
{
    public static function read(Request $request): stdClass
    {
        if (!$request->isJson()) {
            throw new DeskError('E-MEDIA');
        }

        $body = $request->getContent();
        try {
            $value = json_decode($body, flags: JSON_THROW_ON_ERROR, depth: 32);
        } catch (JsonException) {
            DeskInput::invalid('body');
        }
        if (!$value instanceof stdClass || self::hasDuplicateKeys($body)) {
            DeskInput::invalid('body');
        }

        return $value;
    }

    private static function hasDuplicateKeys(string $json): bool
    {
        // The JSON is valid at this point. Skip complete string tokens so braces and
        // escaped quotes in values cannot change the object stack.
        if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"\s*:?|[{}]~s', $json, $matches) === false) {
            DeskInput::invalid('body');
        }
        $objects = [];
        foreach ($matches[0] as $lexeme) {
            if ($lexeme === '{') {
                $objects[] = [];
            } elseif ($lexeme === '}') {
                array_pop($objects);
            } elseif (str_ends_with($lexeme, ':')) {
                $key = json_decode(rtrim(substr($lexeme, 0, -1)), flags: JSON_THROW_ON_ERROR);
                $index = count($objects) - 1;
                if ($objects[$index][$key] ?? false) {
                    return true;
                }
                $objects[$index][$key] = true;
            }
        }

        return false;
    }
}
