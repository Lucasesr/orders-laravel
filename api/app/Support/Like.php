<?php

namespace App\Support;

/** Escapa % e _ para que a busca seja literal. A comparação de caixa e acentos vem da collation do MySQL. */
final class Like
{
    public static function contains(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }
}
