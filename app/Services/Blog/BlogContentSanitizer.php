<?php

namespace App\Services\Blog;

use App\Support\TextEncoding;
use DOMDocument;
use DOMElement;
use DOMNode;

class BlogContentSanitizer
{
    private const ALLOWED_TAGS = [
        'p',
        'br',
        'strong',
        'em',
        'u',
        's',
        'blockquote',
        'pre',
        'code',
        'ul',
        'ol',
        'li',
        'h2',
        'h3',
        'h4',
        'a',
    ];

    private const ALLOWED_ATTRIBUTES = [
        'a' => ['href', 'target', 'rel'],
    ];

    /**
     * Unwrapping these would turn executable or embedded content into page text
     * or, worse, hoist a live child element out of its wrapper. They are dropped
     * with their whole subtree instead.
     */
    private const DROPPED_SUBTREES = [
        'script',
        'style',
        'iframe',
        'frame',
        'frameset',
        'object',
        'embed',
        'applet',
        'template',
        'noscript',
        'svg',
        'math',
        'form',
        'input',
        'button',
        'select',
        'option',
        'textarea',
        'link',
        'meta',
        'base',
    ];

    public function sanitize(?string $html): string
    {
        $html = TextEncoding::normalize((string) $html) ?? '';

        if ($html === '') {
            return '';
        }

        if (! class_exists(DOMDocument::class)) {
            return $this->sanitizeWithoutDom($html);
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        $document->loadHTML(
            '<?xml encoding="UTF-8"><div>'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        $body = $document->getElementsByTagName('div')->item(0);

        if ($body) {
            $this->sanitizeNode($body);
        }

        $output = '';

        foreach ($body?->childNodes ?? [] as $node) {
            $output .= $document->saveHTML($node) ?: '';
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return trim($output);
    }

    private function sanitizeWithoutDom(string $html): string
    {
        return htmlspecialchars(
            trim(strip_tags($html)),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );
    }

    /**
     * Walks the live child list rather than a snapshot: unwrapping hoists the
     * removed element's children into this node, and those must be re-inspected
     * or a payload wrapped in a disallowed tag would escape sanitisation.
     */
    private function sanitizeNode(DOMNode $node): void
    {
        $child = $node->firstChild;

        while ($child !== null) {
            $next = $child->nextSibling;

            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);

                if (in_array($tag, self::DROPPED_SUBTREES, true)) {
                    $child->parentNode?->removeChild($child);
                    $child = $next;

                    continue;
                }

                if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                    $hoisted = $child->firstChild;
                    $this->unwrapNode($child);
                    $child = $hoisted ?? $next;

                    continue;
                }

                $this->sanitizeAttributes($child, $tag);
            }

            $this->sanitizeNode($child);
            $child = $next;
        }
    }

    private function sanitizeAttributes(DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED_ATTRIBUTES[$tag] ?? [];

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->nodeName);

            if (! in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->nodeName);

                continue;
            }

            $value = trim((string) $attribute->nodeValue);

            if ($tag === 'a' && $name === 'href' && ! $this->isSafeHref($value)) {
                $element->removeAttribute('href');
            }
        }

        if ($tag === 'a') {
            $href = trim((string) $element->getAttribute('href'));

            if ($href !== '' && str_starts_with($href, 'http')) {
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer');
            } else {
                $element->removeAttribute('target');
                $element->removeAttribute('rel');
            }
        }
    }

    private function isSafeHref(string $href): bool
    {
        if ($href === '') {
            return false;
        }

        if (str_starts_with($href, '/') || str_starts_with($href, '#')) {
            return true;
        }

        return (bool) preg_match('/^(https?:|mailto:|tel:)/i', $href);
    }

    private function unwrapNode(DOMElement $element): void
    {
        $parent = $element->parentNode;

        if (! $parent) {
            return;
        }

        while ($element->firstChild) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }
}
