<?php

namespace App\Admin\Descriptions;

interface DescriptionGenerator
{
    /** @param array{name: ?string, brand: ?string, specifications: array} $facts */
    public function generate(array $facts): DescriptionDraft;
}
