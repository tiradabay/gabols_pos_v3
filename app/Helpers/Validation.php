<?php

declare(strict_types=1);

function sanitize_input(string $value): string
{
    return trim(strip_tags($value));
}
