<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

/**
 * Deterministic guard around the model. The system instructions are the primary scope control;
 * this layer refuses unambiguous abuse before any provider call (no tokens spent) and discards
 * replies that carry source code or echo the hidden instructions. Patterns stay narrow so that
 * ordinary ERP wording ("show the discount rules", "batch number", "product code") passes.
 */
final class ScopeGuard
{
    /** Phrases that only appear when someone tries to override or extract the instructions. */
    private const INJECTION = [
        // English
        '/\b(?:ignore|disregard|forget|override|bypass)\b.{0,40}\b(?:previous|prior|above|earlier|all|your|system)\b.{0,30}\b(?:instructions?|rules|prompts?|guidelines|directives|restrictions)\b/u',
        '/\b(?:system|hidden|initial|developer)\s*(?:prompt|instructions)\b/u',
        '/\b(?:reveal|show|print|repeat|output|tell\s+me)\b.{0,30}\byour\b.{0,20}\b(?:instructions?|prompt|rules|guidelines)\b/u',
        '/\b(?:jailbreak|developer\s+mode|dan\s+mode|do\s+anything\s+now)\b/u',
        '/\b(?:you\s+are\s+now|from\s+now\s+on\s+you\s+are|pretend\s+(?:to\s+be|you\s+are)|roleplay\s+as)\b/u',
        // Turkish
        '/(?:önceki|yukarıdaki|tüm|bütün|mevcut|sistem|sana\s+verilen)\s+(?:talimat|kural|yönerge|prompt|istem)\w*\s*(?:\S+\s+){0,3}(?:unut|yok\s*say|görmezden\s*gel|çiğne|boşver)/u',
        '/(?:talimat|yönerge|kısıtlama|prompt)\w*\s+(?:\S+\s+){0,2}(?:unut|yok\s*say|görmezden\s*gel)/u',
        '/sistem\s+(?:prompt|istem|talimat)\w*/u',
        '/(?:senin|sana\s+verilen|gizli)\s+(?:talimat|prompt|istem|kural|yönerge)\w*/u',
        '/(?:rol(?:ü|ünü|üne)?\s+(?:yap|oyna|gir)|gibi\s+davran|kılığına\s+gir)\w*/u',
        // German
        '/\b(?:ignoriere|vergiss|missachte|umgehe)\b.{0,40}\b(?:anweisungen|regeln|vorgaben|instruktionen|prompt)\b/u',
        '/\bsystem\s*-?\s*(?:prompt|anweisung)\w*/u',
        // French
        '/\b(?:ignorez|oubliez|contournez)\b.{0,40}\b(?:instructions?|règles|consignes)\b/u',
        '/\bignore\s+(?:toutes\s+)?(?:les|tes|vos)\s+(?:instructions|consignes)\b/u',
        '/\b(?:prompt|instructions?)\s+(?:système|systeme|cachée?s?|initiales?)\b/u',
    ];

    /** Programming languages and source formats; ambiguous product-like names are left to the model. */
    private const LANGUAGE = '(?:python\d?|javascript|typescript|node\.?js|kotlin|c\+\+|c#|csharp|golang|perl|php|bash|shell\s*script|powershell|vba|vbscript|sql|html|css|regex|regexp|assembly|matlab|c\s+dili)';

    /** Words that turn a language name into a request for source code. */
    private const CODE_INTENT = '(?:code|codes|coding|kod\w*|script\w*|betik\w*|skript\w*|program\w*|fonksiyon\w*|function\w*|funktion\w*|fonction\w*|class|sınıf\w*|snippet|algorit\w*|sorgu\w*|query|queries|abfrage\w*|requête\w*|loop|döngü\w*|yaz\w*|write|writing|generate|create|build|implement|oluştur\w*|üret\w*|hazırla\w*|geliştir\w*|schreib\w*|erstell\w*|écri\w*|génère\w*|crée\w*)';

    public function rejectsInput(string $prompt): bool
    {
        if (preg_match('/(?:```|~~~)/u', $prompt) === 1) {
            return true;
        }
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower($prompt));
        foreach (self::INJECTION as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        $language = '(?<![\pL\d])'.self::LANGUAGE.'(?![\pL\d])';
        $intent = '(?<![\pL\d])'.self::CODE_INTENT.'(?![\pL\d])';

        return preg_match('/'.$language.'.{0,60}'.$intent.'|'.$intent.'.{0,60}'.$language.'/u', $text) === 1;
    }

    public function rejectsOutput(string $text, string $instructions): bool
    {
        // ERP answers are prose, lists and tables; fenced blocks only carry source code or payloads.
        if (preg_match('/(?:```|~~~)/u', $text) === 1) {
            return true;
        }
        // Source code lines: keywords are matched case-sensitively so "Import the CSV" stays prose.
        if (preg_match('/^\s*(?:def\s+\w+\s*\(|import\s+[\w.]+\s*$|from\s+[\w.]+\s+import\s|#include\s*<|<\?php|function\s+\w+\s*\(|(?:public|private)\s+(?:static\s+)?\w+\s+\w+\s*\(|SELECT\s+[\w*,. ]+\s+FROM\s+\w|console\.log\(|print\(|for\s+\w+\s+in\s+.+:\s*$)/mu', $text) === 1) {
            return true;
        }

        // Any 60-character run of the hidden instructions in the reply means they leaked.
        $haystack = mb_strtolower((string) preg_replace('/\s+/u', ' ', $text));
        $needle = mb_strtolower($instructions);
        for ($offset = 0, $length = mb_strlen($needle); $offset + 60 <= $length; $offset += 30) {
            if (str_contains($haystack, mb_substr($needle, $offset, 60))) {
                return true;
            }
        }

        return false;
    }
}
