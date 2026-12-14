<?php

namespace Demo;

class RequestSender
{
    public function send(string $url, array $options): string
    {
        return (new FailoverSender())->send(strtolower($url), $options);
    }
}

class FailoverSender
{
    public function send(string $target, array $options): string
    {
        return (new EgressOptions())->merge($target, $options);
    }
}

class EgressOptions
{
    public function merge(string $target, array $options): string
    {
        return $target . count($options);
    }
}
