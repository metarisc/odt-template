<?php

require __DIR__.'/../vendor/autoload.php';

use Metarisc\OdtParser\Parser;

const TEXT_NAMESPACE     = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
const STYLE_NAMESPACE    = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';
const MANIFEST_NAMESPACE = 'urn:oasis:names:tc:opendocument:xmlns:manifest:1.0';

function assertTest(bool $condition, string $message) : void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function loadTestXml(string $xml, string $path) : DOMDocument
{
    $document = new DOMDocument();
    assertTest($document->loadXML($xml, \LIBXML_NONET), sprintf('%s is not well-formed XML.', $path));

    return $document;
}

$lexicalText = 'A<&>" $1 \\1 \\\\ B'."\x01".'C'."\x0B".'D';
$ast         = [
    'root' => [
        'children' => [
            [
                'children' => [
                    [
                        'detail' => 0,
                        'format' => 1,
                        'mode' => 'normal',
                        'style' => '',
                        'text' => $lexicalText,
                        'type' => 'text',
                        'version' => 1,
                    ],
                ],
                'direction' => null,
                'format' => '',
                'indent' => 0,
                'type' => 'paragraph',
                'version' => 1,
            ],
        ],
        'direction' => null,
        'format' => '',
        'indent' => 0,
        'type' => 'root',
        'version' => 1,
    ],
];

$template = file_get_contents(__DIR__.'/template.odt');
if (false === $template) {
    throw new RuntimeException('Unable to read the ODT test template.');
}

$outputPath = tempnam(sys_get_temp_dir(), 'lexical-odt-');
if (false === $outputPath) {
    throw new RuntimeException('Unable to create a temporary ODT file.');
}
unlink($outputPath);

try {
    $odt = (new Parser())->parse($template, [[
        'title' => 'Lexical integrity test',
        'value_a' => '',
        'value_b' => '',
        'multiple_data' => [
            ['name' => 'foo', 'test_data' => false],
            ['name' => 'bar', 'test_data' => true],
        ],
        'test_date' => '2024-01-01',
        'markdown_content' => '',
        'ast' => json_encode($ast, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
    ]]);
    $odt->saveAsFile($outputPath)->close();

    $archive = new ZipArchive();
    if (true !== $archive->open($outputPath)) {
        throw new RuntimeException('Unable to open the generated ODT archive.');
    }

    try {
        assertTest('mimetype' === $archive->getNameIndex(0), 'mimetype is not the first ODT archive entry.');
        $mimetype = $archive->statIndex(0);
        assertTest(is_array($mimetype) && ZipArchive::CM_STORE === $mimetype['comp_method'], 'mimetype must be stored without compression.');

        $archiveNames = [];
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $name = $archive->getNameIndex($index);
            assertTest(false !== $name, 'Unable to read an ODT archive entry name.');
            $archiveNames[] = $name;

            if ('xml' === mb_strtolower(pathinfo($name, \PATHINFO_EXTENSION)) || 'rdf' === mb_strtolower(pathinfo($name, \PATHINFO_EXTENSION))) {
                $xml = $archive->getFromIndex($index);
                assertTest(false !== $xml, sprintf('Unable to read %s from the ODT archive.', $name));
                loadTestXml($xml, $name);
            }
        }

        $manifestXml = $archive->getFromName('META-INF/manifest.xml');
        assertTest(false !== $manifestXml, 'The ODT manifest is missing.');
        $manifest = loadTestXml($manifestXml, 'META-INF/manifest.xml');

        $manifestPaths = [];
        foreach ($manifest->getElementsByTagNameNS(MANIFEST_NAMESPACE, 'file-entry') as $entry) {
            $manifestPaths[] = $entry->getAttributeNS(MANIFEST_NAMESPACE, 'full-path');
        }

        foreach ($archiveNames as $name) {
            if ('mimetype' === $name || 'META-INF/manifest.xml' === $name || '/' === mb_substr($name, -1)) {
                continue;
            }

            assertTest(in_array($name, $manifestPaths, true), sprintf('%s is missing from the ODT manifest.', $name));
        }

        foreach ($manifestPaths as $name) {
            if ('/' !== $name) {
                $exists = in_array($name, $archiveNames, true);
                if (!$exists && '/' === mb_substr($name, -1)) {
                    foreach ($archiveNames as $archiveName) {
                        if (str_starts_with($archiveName, $name)) {
                            $exists = true;
                            break;
                        }
                    }
                }
                assertTest($exists, sprintf('The ODT manifest references missing entry %s.', $name));
            }
        }

        $contentXml = $archive->getFromName('content.xml');
        assertTest(false !== $contentXml, 'content.xml is missing from the ODT archive.');
        $contentDocument = loadTestXml($contentXml, 'content.xml');

        $text = '';
        foreach ($contentDocument->getElementsByTagNameNS(TEXT_NAMESPACE, 'p') as $paragraph) {
            $text .= $paragraph->textContent;
        }

        assertTest(str_contains($text, 'A<&>" $1 \\1 \\\\ BCD'), 'Lexical text was not preserved during XML insertion.');
        assertTest(!str_contains($text, "\x01") && !str_contains($text, "\x0B"), 'XML 1.0 control characters were not removed.');

        $xpath = new DOMXPath($contentDocument);
        $xpath->registerNamespace('text', TEXT_NAMESPACE);
        $styledSpans = $xpath->query('//text:p/text:span[@text:style-name]');
        assertTest(false !== $styledSpans && $styledSpans->length > 0, 'Lexical formatting was not preserved.');

        $styleName  = $styledSpans->item(0)->getAttributeNS(TEXT_NAMESPACE, 'style-name');
        $styleFound = false;
        foreach ($contentDocument->getElementsByTagNameNS(STYLE_NAMESPACE, 'style') as $style) {
            if ($styleName === $style->getAttributeNS(STYLE_NAMESPACE, 'name')) {
                $styleFound = true;
                break;
            }
        }
        assertTest($styleFound, 'The Lexical formatting style is missing from content.xml.');
    } finally {
        $archive->close();
    }
} finally {
    if (file_exists($outputPath)) {
        unlink($outputPath);
    }
}

echo "Lexical ODT integrity tests passed.\n";
