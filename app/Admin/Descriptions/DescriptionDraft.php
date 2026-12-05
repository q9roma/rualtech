<?php

namespace App\Admin\Descriptions;

/** Stable response contract shared by demo and future server-side providers. */
final readonly class DescriptionDraft implements \JsonSerializable
{
    /**
     * @param  list<string>  $missing
     * @param  list<string>  $uncertain  Exact substrings of $draft that need editor attention
     */
    public function __construct(
        public string $status,
        public string $draft,
        public string $mode,
        public string $notice,
        public array $missing = [],
        public ?int $confidence = null,
        public array $uncertain = [],
        public ?array $assessment = null,
    ) {}

    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
