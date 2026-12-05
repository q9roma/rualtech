<?php

namespace App\Admin\Search;

interface CatalogQueryInterpreter
{
    /** @return array{terms: array<string>, ignored: array<string>, mode: string, notice: string, needs_refinement: bool} */
    public function interpret(string $query): array;
}
