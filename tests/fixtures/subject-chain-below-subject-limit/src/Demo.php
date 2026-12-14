<?php

namespace Demo;

class SubjectOrigin
{
    public function run(string $html): string
    {
        return (new SubjectMiddleA())->relay($html);
    }
}

class SubjectMiddleA
{
    public function relay(string $html): string
    {
        return (new SubjectMiddleB())->relay($html);
    }
}

class SubjectMiddleB
{
    public function relay(string $html): string
    {
        return (new SubjectTerminal())->consume($html);
    }
}

class SubjectTerminal
{
    public function consume(string $html): string
    {
        return strtoupper($html);
    }
}
