<?php

namespace Demo;

class EmbedRenderer
{
    public function media(string $embed, string $postUrl): string
    {
        $rendered = strtolower($embed);

        return $rendered !== '' ? $rendered : (new FallbackRenderer())->fallback($postUrl);
    }
}

class FallbackRenderer
{
    public function fallback(string $postUrl): string
    {
        return (new LinkRenderer())->linkParagraph($postUrl);
    }
}

class LinkRenderer
{
    public function linkParagraph(string $postUrl): string
    {
        return (new HtmlEscape())->text($postUrl);
    }
}

class HtmlEscape
{
    public function text(string $postUrl): string
    {
        return htmlspecialchars($postUrl);
    }
}
