<?php

namespace Demo;

class Cfg
{
}

class RelayOrigin
{
    public function run(Cfg $config): void
    {
        (new RelayMiddle())->relay($config);
    }
}

class RelayMiddle
{
    public function relay(Cfg $config): void
    {
        (new RelayTerminal())->consume($config);
    }
}

class RelayTerminal
{
    public function consume(Cfg $config): void
    {
        $config->go();
    }
}
