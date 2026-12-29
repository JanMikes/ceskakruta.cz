<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Value\Admin;

use CeskaKruta\Web\Exceptions\PohodaRequestFailed;

/**
 * `responsePack` of mServer (https://www.stormware.cz/pohoda/xml/podrobnosti/). Pohoda answers HTTP 200 also when it refuses
 * a document. The result is in `state` on several levels: the pack, its item, the document and every `importDetails/detail`.
 * Only an explicit `error` is a refusal: `warning` means that the document was created.
 */
final readonly class PohodaResponse
{
    /** "Nelze vytvořit kvůli duplicitě": a document with the requested number exists */
    private const string DUPLICATE = '109';

    private const array NAMESPACES = [
        'rsp' => 'http://www.stormware.cz/schema/version_2/response.xsd',
        'lAdb' => 'http://www.stormware.cz/schema/version_2/list_addBook.xsd',
        'adb' => 'http://www.stormware.cz/schema/version_2/addressbook.xsd',
        'rdc' => 'http://www.stormware.cz/schema/version_2/documentresponse.xsd',
    ];

    private function __construct(
        private \DOMXPath $xpath,
    ) {
    }

    /**
     * @throws PohodaRequestFailed
     */
    public static function fromXml(string $xml): self
    {
        $document = new \DOMDocument();

        if ($xml === '' || !@$document->loadXML($xml, LIBXML_NONET)) {
            throw new PohodaRequestFailed('Pohoda response is not a valid XML document.');
        }

        $xpath = new \DOMXPath($document);
        foreach (self::NAMESPACES as $prefix => $namespace) {
            $xpath->registerNamespace($prefix, $namespace);
        }

        return new self($xpath);
    }

    public function firstValue(string $xpath): null|string
    {
        return $this->values($xpath)[0] ?? null;
    }

    public function isRefused(): bool
    {
        return $this->values('/rsp:responsePack/@state | /rsp:responsePack/rsp:responsePackItem/@state | /rsp:responsePack/rsp:responsePackItem/*/@state | //rdc:importDetails/rdc:detail/rdc:state', 'error') !== [];
    }

    public function isDuplicate(): bool
    {
        return $this->values('//rdc:importDetails/rdc:detail[normalize-space(rdc:state) = "error"]/rdc:errno', self::DUPLICATE) !== [];
    }

    /**
     * Reasons of the refusal as Pohoda wrote them, e.g. "Číselná řada nenalezena (110)".
     */
    public function reason(): string
    {
        $reasons = [];
        $details = $this->xpath->query('//rdc:importDetails/rdc:detail[normalize-space(rdc:state) = "error"]');

        foreach ($details !== false ? $details : [] as $detail) {
            if (!$detail instanceof \DOMElement) {
                continue;
            }

            $note = trim($detail->getElementsByTagNameNS(self::NAMESPACES['rdc'], 'note')->item(0)->textContent ?? '');
            $number = trim($detail->getElementsByTagNameNS(self::NAMESPACES['rdc'], 'errno')->item(0)->textContent ?? '');
            $reasons[] = trim($note . ($number !== '' ? ' (' . $number . ')' : ''));
        }

        if ($reasons === []) {
            $reasons = $this->values('/rsp:responsePack/@note | /rsp:responsePack/rsp:responsePackItem/@note');
        }

        $reason = implode(', ', array_unique(array_filter($reasons)));

        return $reason !== '' ? mb_substr($reason, 0, 500) : 'bez udání důvodu';
    }

    /**
     * @return list<string> non-empty values, optionally only the ones equal to $equalTo
     */
    private function values(string $xpath, null|string $equalTo = null): array
    {
        $nodes = $this->xpath->query($xpath);
        $values = [];

        foreach ($nodes !== false ? $nodes : [] as $node) {
            $value = $node instanceof \DOMNode ? trim((string) $node->nodeValue) : '';

            if ($value !== '' && ($equalTo === null || $value === $equalTo)) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
