<?php
declare(strict_types=1);

final class IngredientInputException extends InvalidArgumentException
{
    public function __construct(public readonly array $fieldErrors)
    {
        parent::__construct('Please correct the highlighted ingredient fields.');
    }
}
