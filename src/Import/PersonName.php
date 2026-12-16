<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Normalizer;

final class PersonName
{
    /**
     * Normalises a first or last name. The value must be valid UTF-8.
     */
    public static function normalise(string $name): string
    {
        $name = (string) Normalizer::normalize($name, Normalizer::FORM_C);
        $name = mb_trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $name));

        $isMixedCase = preg_match('/\p{Lu}/u', $name) === 1 && preg_match('/\p{Ll}/u', $name) === 1;

        return $isMixedCase ? $name : self::capitaliseEachPart($name);
    }

    /**
     * Starts a new part after anything that isn't a letter, so O'BRIEN becomes O'Brien.
     */
    private static function capitaliseEachPart(string $name): string
    {
        // \p{Lm} holds letter-like marks such as the glottal stop in Tuʻipulotu, which don't start a part.
        return (string) preg_replace_callback(
            '/(?!\p{Lm})\p{L}[\p{L}\p{M}]*/u',
            static fn (array $part): string => mb_strtoupper(mb_substr($part[0], 0, 1))
                . mb_strtolower(mb_substr($part[0], 1)),
            $name,
        );
    }
}
