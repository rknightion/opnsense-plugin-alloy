<?php

// SPDX-License-Identifier: BSD-2-Clause

declare(strict_types=1);

namespace OPNsense\Alloy;

final class Fragments
{
    /** Guard the containing block. Alloy validates the resulting syntax and component schemas. */
    public static function check(string $text, bool $fleet, bool $standalone): void
    {
        Catalogue::check(preg_match('/\r(?!\n)/', $text) === 0, 'fragment.newline');
        $depth = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            $next = $text[$i + 1] ?? '';
            if ($c === '/' && $next === '/') {
                $i += strcspn($text, "\n", $i);
            } elseif ($c === '/' && $next === '*') {
                $end = strpos($text, '*/', $i + 2);
                Catalogue::check($end !== false, 'fragment.comment');
                $i = $end + 1;
            } elseif ($c === '"' || $c === '`') {
                $start = $i + 1;
                while (++$i < $length && $text[$i] !== $c) {
                    if ($c === '"' && $text[$i] === '\\') {
                        $i++;
                    }
                    if ($c === '"') {
                        Catalogue::check($i < $length && $text[$i] !== "\n" && $text[$i] !== "\r", 'fragment.string');
                    }
                }
                Catalogue::check($i < $length, 'fragment.string');
                if ($standalone && $depth === 0) {
                    // Top-level string tokens here are component labels. Reject ambiguous escapes.
                    $label = substr($text, $start, $i - $start);
                    Catalogue::check(
                        !str_contains($label, '\\')
                        && !preg_match('/^opnsense_(host|self|metrics|logs|[a-f0-9]{32})$/D', $label),
                        'fragment.reserved'
                    );
                }
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                Catalogue::check(--$depth >= 0, 'fragment.escape');
            } elseif ($fleet && $c === 'i' && substr_compare($text, 'insecure_skip_verify', $i, 20) === 0) {
                throw new \InvalidArgumentException('fragment.tls');
            }
        }
        Catalogue::check($depth === 0, 'fragment.braces');
    }
}
