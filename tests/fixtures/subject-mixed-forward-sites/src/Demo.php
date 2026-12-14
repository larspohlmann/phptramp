<?php

namespace Demo;

class MixedOrigin
{
    public function run(string $value, bool $keep): ?string
    {
        if ($keep) {
            return (new MixedTerminal())->consume($value);
        } else {
            (new MixedTerminal())->consume($value);

            return null;
        }
    }
}

class MixedTerminal
{
    public function consume(string $value): string
    {
        return strtoupper($value);
    }
}
