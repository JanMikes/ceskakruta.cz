<?php

declare(strict_types=1);

namespace CeskaKruta\Web\Services\Http;

/**
 * Bodies of API requests and responses for the log: contact data are replaced by their length (`*** (12)`), the length is
 * what a refused request is usually about. The order number stays, the contact data are in the administration.
 */
final class PersonalDataMask
{
    // Docker splits log records longer than 16 kB, the rest is for JSON escaping and the other fields
    private const int MAX_LENGTH = 10_000;

    private const string JSON_FIELDS = '/^(delivery)?(contactname|companyname|phonenumber|email|street|streetline1|streetline2|note)$/i';

    private const array XML_ELEMENTS = ['company', 'name', 'surname', 'street', 'phone', 'mobilPhone', 'fax', 'email', 'note'];

    // Notes of a response say why a document was refused
    private const string XML_RESPONSE_NAMESPACE = 'http://www.stormware.cz/schema/version_2/documentresponse.xsd';

    public static function apply(string $body): string
    {
        $masked = match (substr(ltrim($body, "\u{FEFF} \n\r\t"), 0, 1)) {
            '{', '[' => self::json($body),
            '<' => self::xml($body),
            default => null,
        } ?? mb_scrub($body, 'UTF-8');

        if (strlen($masked) <= self::MAX_LENGTH) {
            return $masked;
        }

        return mb_strcut($masked, 0, self::MAX_LENGTH, 'UTF-8') . sprintf('… (%d bytes)', strlen($body));
    }

    private static function json(string $body): null|string
    {
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return null;
        }

        array_walk_recursive($data, static function (mixed &$value, int|string $key): void {
            if (is_string($value) && $value !== '' && preg_match(self::JSON_FIELDS, (string) $key) === 1) {
                $value = self::length($value);
            }
        });

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $json !== false ? $json : null;
    }

    private static function xml(string $body): null|string
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = false;

        if ($body === '' || !@$document->loadXML($body, LIBXML_NONET)) {
            return null;
        }

        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->childElementCount === 0
                && $element->textContent !== ''
                && $element->namespaceURI !== self::XML_RESPONSE_NAMESPACE
                && in_array($element->localName, self::XML_ELEMENTS, true)
            ) {
                $element->textContent = self::length($element->textContent);
            }
        }

        // Pohoda answers in Windows-1250
        $document->encoding = 'UTF-8';
        $xml = $document->saveXML($document->documentElement);

        return $xml !== false ? $xml : null;
    }

    private static function length(string $value): string
    {
        return sprintf('*** (%d)', mb_strlen($value));
    }
}
