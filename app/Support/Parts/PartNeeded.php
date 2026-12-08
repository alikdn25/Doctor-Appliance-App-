<?php

namespace App\Support\Parts;

/**
 * "Part needed" said in a booking (December 8 task): "need a part", "part needed", "order a part", "нужна запчасть",
 * "заказать деталь"… A booking that says so is saved with the status Need to order parts.
 */
class PartNeeded
{
    private const PATTERNS = [
        // English: need(s) / needed a part, part(s) needed / required, order(ing) a part, waiting on a part.
        '/\bneeds?\s+(?:to\s+order\s+)?(?:an?\s+|the\s+|new\s+|some\s+)*(?:[\w-]+\s+){0,2}parts?\b/iu',
        '/\bparts?\s+(?:is\s+|are\s+)?(?:needed|required|to\s+order)\b/iu',
        '/\border(?:ing)?\s+(?:an?\s+|the\s+|new\s+|some\s+)*(?:[\w-]+\s+){0,2}parts?\b/iu',
        '/\bwaiting\s+(?:on|for)\s+(?:an?\s+|the\s+)?parts?\b/iu',
        // Russian: нужна / нужен / нужно / надо + запчасть / деталь; заказать / заказ запчасти / детали.
        '/(?:нужн[аоыя]?|надо|требуется|потребуется)\s+(?:\S+\s+){0,2}(?:запчаст|запасн\S*\s+част|детал)/iu',
        '/(?:заказ\S*)\s+(?:\S+\s+){0,2}(?:запчаст|запасн\S*\s+част|детал)/iu',
        '/(?:запчаст\S*|детал\S*)\s+(?:нужн|надо|заказ)/iu',
    ];

    public static function said(?string $text): bool
    {
        $text = trim((string) $text);

        if ($text === '') {
            return false;
        }

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
