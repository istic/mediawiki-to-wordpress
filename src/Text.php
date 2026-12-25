<?php

namespace Ludoistic\WikiImport;

class Text
{
    /** Without mbstring, accented capitals are left as they are. */
    public static function lower(string $text): string
    {
        // Not strtolower(): before PHP 8.2 it follows the locale, which can corrupt UTF-8.
        return function_exists('mb_strtolower')
            ? mb_strtolower($text)
            : strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}
