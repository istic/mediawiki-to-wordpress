<?php

namespace Ludoistic\WikiImport;

class Text
{
    /** Without mbstring, accented capitals are left as they are. */
    public static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
    }
}
