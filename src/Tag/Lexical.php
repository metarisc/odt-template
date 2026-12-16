<?php

namespace Metarisc\OdtParser\Tag;

use Kdubuc\Odt\Odt;
use Assert\Assertion;
use Kdubuc\Odt\Tag\Tag;
use Adbar\Dot as ArrayDot;
use Metarisc\LexicalParser\Converter\Converter;

class Lexical extends Tag
{
    private const OFFICE_NAMESPACE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';

    private const TEXT_NAMESPACE = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';

    protected function getRegex() : string
    {
        return "/{lexical:(?'key'[\w.]+)}/";
    }

    protected function render(Odt $odt, ArrayDot $data, array $tag_infos) : Odt
    {
        Assertion::string($tag_infos[0]);
        $tag = $tag_infos[0];

        $key = $tag_infos['key'];
        Assertion::string($key);

        /** @var string|null $value */
        $value = $data->get($key);
        /** @var array|null $decoded */
        $decoded = json_decode($value ?? '', true);

        $contentDocument = $this->loadXmlDocument($odt->getEntryContents('content.xml'), 'content.xml');
        $contentXPath    = $this->createXPath($contentDocument);

        if (null !== $value && '' !== $value && isset($decoded['root'])) {
            /** @var non-empty-string $result */
            $result             = (new Converter())->convert($value, ['output_format' => 'odt']);
            $lexicalDocument    = $this->loadXmlFragment($result, $contentDocument, 'Lexical output');
            $lexicalXPath       = $this->createXPath($lexicalDocument);
            $lexicalText        = $this->querySingleElement($lexicalXPath, '//office:text', 'Lexical office:text');

            $this->replaceLexicalPlaceholder($contentDocument, $contentXPath, $lexicalText, $tag);
            $this->mergeStyles($contentDocument, $contentXPath, $lexicalXPath);
        } else {
            $this->removePlaceholder($contentXPath, $tag);
        }

        $content = $contentDocument->saveXML();
        if (false === $content) {
            throw new \RuntimeException('Unable to serialize content.xml after Lexical rendering.');
        }

        $odt->addFromString('content.xml', $content);

        return $odt;
    }

    private function loadXmlDocument(string $xml, string $source) : \DOMDocument
    {
        if ('' === $xml) {
            throw new \RuntimeException(\sprintf('%s is empty.', $source));
        }

        $document             = new \DOMDocument();
        $previousErrorSetting = libxml_use_internal_errors(true);

        try {
            if (!$document->loadXML($xml, \LIBXML_NONET)) {
                $errors  = libxml_get_errors();
                $message = isset($errors[0]) ? trim($errors[0]->message) : 'Unknown XML parsing error.';

                throw new \RuntimeException(\sprintf('Unable to parse %s: %s', $source, $message));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorSetting);
        }

        return $document;
    }

    private function loadXmlFragment(string $fragment, \DOMDocument $contextDocument, string $source) : \DOMDocument
    {
        $root = $contextDocument->documentElement;
        if (null === $root) {
            throw new \RuntimeException('content.xml has no document element.');
        }

        preg_match_all('/<\/?([A-Za-z_][A-Za-z0-9_.-]*):[A-Za-z_][A-Za-z0-9_.-]*(?=[\s\/>])/', $fragment, $elementPrefixes);
        preg_match_all('/\s([A-Za-z_][A-Za-z0-9_.-]*):[A-Za-z_][A-Za-z0-9_.-]*\s*=/', $fragment, $attributePrefixes);

        $prefixes   = array_unique(array_merge($elementPrefixes[1], $attributePrefixes[1]));
        $namespaces = [];
        foreach ($prefixes as $prefix) {
            if ('xml' === $prefix || 'xmlns' === $prefix) {
                continue;
            }

            /** @var string|null $namespace */
            $namespace = $root->lookupNamespaceURI($prefix);
            if (null !== $namespace) {
                $namespaces[] = \sprintf(
                    'xmlns:%s="%s"',
                    $prefix,
                    htmlspecialchars($namespace, \ENT_QUOTES | \ENT_XML1, 'UTF-8')
                );
            }
        }

        $xml = '<lexical-fragment '.implode(' ', $namespaces).'>'.$fragment.'</lexical-fragment>';

        return $this->loadXmlDocument($xml, $source);
    }

    private function createXPath(\DOMDocument $document) : \DOMXPath
    {
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('office', self::OFFICE_NAMESPACE);
        $xpath->registerNamespace('text', self::TEXT_NAMESPACE);

        return $xpath;
    }

    private function querySingleElement(\DOMXPath $xpath, string $query, string $description) : \DOMElement
    {
        $elements = $xpath->query($query);
        $element  = false === $elements ? null : $elements->item(0);

        if (false === $elements || 1 !== $elements->length || !($element instanceof \DOMElement)) {
            throw new \RuntimeException(\sprintf('Expected exactly one %s element.', $description));
        }

        return $element;
    }

    private function replaceLexicalPlaceholder(\DOMDocument $contentDocument, \DOMXPath $contentXPath, \DOMElement $lexicalText, string $tag) : void
    {
        $paragraphs = $contentXPath->query('//text:p');

        if (false === $paragraphs) {
            throw new \RuntimeException('Unable to find text paragraphs in content.xml.');
        }

        $replacedParagraph = false;
        foreach (iterator_to_array($paragraphs) as $paragraph) {
            if (!($paragraph instanceof \DOMElement) || $tag !== trim($paragraph->textContent)) {
                continue;
            }

            $this->replaceParagraph($contentDocument, $paragraph, $lexicalText);
            $replacedParagraph = true;
        }

        if ($replacedParagraph) {
            return;
        }

        $textNodes = $contentXPath->query('//text()');
        if (false === $textNodes) {
            throw new \RuntimeException('Unable to find text nodes in content.xml.');
        }

        $sourceParagraph = $this->getSingleLexicalParagraph($lexicalText);
        $replacedText    = false;

        foreach (iterator_to_array($textNodes) as $textNode) {
            if (!($textNode instanceof \DOMText) || !str_contains($textNode->nodeValue ?? '', $tag)) {
                continue;
            }

            $this->replaceInlinePlaceholder($contentDocument, $textNode, $sourceParagraph, $tag);
            $replacedText = true;
        }

        if (!$replacedText) {
            throw new \RuntimeException(\sprintf('Lexical placeholder %s was not found in content.xml.', $tag));
        }
    }

    private function replaceParagraph(\DOMDocument $contentDocument, \DOMElement $paragraph, \DOMElement $lexicalText) : void
    {
        $parent = $paragraph->parentNode;
        if (null === $parent) {
            throw new \RuntimeException('Lexical placeholder paragraph has no parent node.');
        }

        foreach ($lexicalText->childNodes as $child) {
            $parent->insertBefore($contentDocument->importNode($child, true), $paragraph);
        }

        $parent->removeChild($paragraph);
    }

    private function getSingleLexicalParagraph(\DOMElement $lexicalText) : \DOMElement
    {
        $paragraphs = [];
        foreach ($lexicalText->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $paragraphs[] = $child;
            }
        }

        $paragraph = $paragraphs[0] ?? null;
        if (1 !== \count($paragraphs) || !($paragraph instanceof \DOMElement) || self::TEXT_NAMESPACE !== $paragraph->namespaceURI || 'p' !== $paragraph->localName) {
            throw new \RuntimeException('Lexical content used inline must contain exactly one text:p element.');
        }

        return $paragraph;
    }

    private function replaceInlinePlaceholder(\DOMDocument $contentDocument, \DOMText $textNode, \DOMElement $sourceParagraph, string $tag) : void
    {
        $value  = $textNode->nodeValue;
        $parent = $textNode->parentNode;

        if (null === $value || null === $parent) {
            throw new \RuntimeException('Lexical placeholder text node is detached.');
        }

        $parts       = explode($tag, $value);
        $replacement = $contentDocument->createDocumentFragment();

        foreach ($parts as $index => $part) {
            if ('' !== $part) {
                $replacement->appendChild($contentDocument->createTextNode($part));
            }

            if ($index < \count($parts) - 1) {
                foreach ($sourceParagraph->childNodes as $child) {
                    $replacement->appendChild($contentDocument->importNode($child, true));
                }
            }
        }

        $parent->replaceChild($replacement, $textNode);
    }

    private function removePlaceholder(\DOMXPath $xpath, string $tag) : void
    {
        $paragraphs = $xpath->query('//text:p');

        if (false === $paragraphs) {
            throw new \RuntimeException('Unable to find text paragraphs in content.xml.');
        }

        $removedParagraph = false;
        foreach (iterator_to_array($paragraphs) as $paragraph) {
            if (!($paragraph instanceof \DOMElement) || $tag !== trim($paragraph->textContent)) {
                continue;
            }

            if (null === $paragraph->parentNode) {
                throw new \RuntimeException('Lexical placeholder paragraph has no parent node.');
            }

            $paragraph->parentNode->removeChild($paragraph);
            $removedParagraph = true;
        }

        if ($removedParagraph) {
            return;
        }

        $textNodes = $xpath->query('//text()');
        if (false === $textNodes) {
            throw new \RuntimeException('Unable to find text nodes in content.xml.');
        }

        foreach (iterator_to_array($textNodes) as $textNode) {
            $value = $textNode instanceof \DOMText ? $textNode->nodeValue : null;
            if (null !== $value && str_contains($value, $tag)) {
                $textNode->nodeValue = str_replace($tag, '', $value);
            }
        }
    }

    private function mergeStyles(\DOMDocument $contentDocument, \DOMXPath $contentXPath, \DOMXPath $lexicalXPath) : void
    {
        $lexicalStyles = $lexicalXPath->query('//office:automatic-styles');
        if (false === $lexicalStyles || 0 === $lexicalStyles->length) {
            return;
        }
        if (1 !== $lexicalStyles->length || !($lexicalStyles->item(0) instanceof \DOMElement)) {
            throw new \RuntimeException('Expected at most one Lexical office:automatic-styles element.');
        }

        $contentStyles = $contentXPath->query('//office:automatic-styles');
        if (false === $contentStyles || $contentStyles->length > 1) {
            throw new \RuntimeException('Expected at most one office:automatic-styles element in content.xml.');
        }

        $sourceStyles = $lexicalStyles->item(0);
        if (!$sourceStyles instanceof \DOMElement) {
            throw new \RuntimeException('Lexical automatic styles are not an XML element.');
        }
        if (0 === $contentStyles->length) {
            $body = $this->querySingleElement($contentXPath, '//office:body', 'office:body');
            if (null === $body->parentNode) {
                throw new \RuntimeException('office:body has no parent node.');
            }
            $body->parentNode->insertBefore($contentDocument->importNode($sourceStyles, true), $body);

            return;
        }

        $targetStyles = $contentStyles->item(0);
        if (!$targetStyles instanceof \DOMElement) {
            throw new \RuntimeException('Automatic styles in content.xml are not an XML element.');
        }
        foreach ($sourceStyles->childNodes as $child) {
            $targetStyles->appendChild($contentDocument->importNode($child, true));
        }
    }
}
