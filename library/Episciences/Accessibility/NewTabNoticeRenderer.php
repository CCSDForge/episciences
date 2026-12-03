<?php

declare(strict_types=1);

namespace Episciences\Accessibility;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\CommonMark\Util\Xml;

/**
 * Renders a NewTabNotice as visually hidden text.
 */
final class NewTabNoticeRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?HtmlElement
    {
        if (!$node instanceof NewTabNotice) {
            return null;
        }

        return new HtmlElement('span', ['class' => 'sr-only'], Xml::escape(' ' . $node->text));
    }
}
