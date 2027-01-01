<?php

namespace Elcreator\aPaywall\Http;

/** The one byte range of a `Range` header (RFC 9110, section 14). */
final class ByteRange
{
    private function __construct(public readonly int $start, public readonly int $end)
    {
    }

    /**
     * Null: send the whole file (no range, several ranges, or not a valid range of bytes).
     * False: the range lies outside the file (416).
     */
    public static function parse(string $header, int $size): self|false|null
    {
        if ($size <= 0 || preg_match('/^bytes=(\d*)-(\d*)$/Di', trim($header), $m) !== 1 || $m[1] . $m[2] === '') {
            return null;
        }

        if ($m[1] === '') {
            $last = (int) $m[2];

            return $last === 0 ? false : new self(max(0, $size - $last), $size - 1);
        }

        $start = (int) $m[1];
        $end = $m[2] === '' ? PHP_INT_MAX : (int) $m[2];

        if ($end < $start) {
            return null;
        }

        return $start >= $size ? false : new self($start, min($end, $size - 1));
    }

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }
}
