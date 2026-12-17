<?php

namespace IacMan\Contracts;

interface DescribesAccount
{
    /** @return array<string, string> */
    public function account(): array;
}
