<?php

namespace Demo;

class Guard
{
    public function fail(string $reason): never
    {
        throw (new ExceptionFactory())->wrap($reason);
    }
}

class ExceptionFactory
{
    public function wrap(string $reason): \RuntimeException
    {
        return (new ExceptionBuilder())->create($reason);
    }
}

class ExceptionBuilder
{
    public function create(string $reason): \RuntimeException
    {
        return new \RuntimeException(strtoupper($reason));
    }
}
