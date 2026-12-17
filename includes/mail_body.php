<?php
// Rebuild basic formatting only. Never copy attributes, remote resources or active content.
function renderMailBody(string $html): string {
    if ($html === '') return '';
    $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!class_exists(DOMDocument::class) || strlen($html) > 1000000) {
        return nl2br($escape(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
    $doc = new DOMDocument();
    $loaded = @$doc->loadHTML('<meta charset="utf-8">' . str_replace("\0", '', $html), LIBXML_NONET);
    if (!$loaded) return $escape($html);

    $render = static function (DOMNode $node) use (&$render, $escape): string {
        if ($node instanceof DOMText) return $escape($node->nodeValue);
        $tag = strtolower($node->nodeName);
        if (in_array($tag, ['style','script','head','iframe','object','svg','math','template'], true)) return '';
        if ($tag === 'br') return '<br>';
        $body = '';
        foreach ($node->childNodes as $child) $body .= $render($child);
        if (!in_array($tag, ['p','div','b','strong','em','i','u','pre','code','blockquote','ul','ol','li','h1','h2','h3','h4','table','tr','th','td'], true)) return $body;
        return "<$tag>$body</$tag>";
    };
    return $render($doc);
}