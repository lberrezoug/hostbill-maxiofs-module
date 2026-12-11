<?php

declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\MaxiofsError;
use PHPUnit\Framework\TestCase;

/** Guard: every text the module produces, and its comments, are English. */
final class ModuleEnglishTextsTest extends TestCase
{
    private const ACCENTS = '/[éèêëàâçùûôîïœÉÈÊÀÂÇÙÛÔÎÏŒ]/u';

    /** Common French words that cannot appear in English texts (checked in string literals and comments only). */
    private const FRENCH_WORDS = '/(?<![\p{L}\p{N}_$-])(le|la|les|du|des|est|pas|sans|avec|pour|dans|une|chaque|jamais|nom|nombre|'
        . 'atteint|conflit|injoignable|invalide|aucun|aucune|erreur|utilisateur|suspendu|mot de passe|cle|requete|'
        . 'reponse|echec|reussi|refuse|maximal|autre|deja|connexion|compte|journal|rôle|exemple|ex)(?![\p{L}\p{N}_-])/iu';

    /** @return list<array{string,string}> [relative path, text of a string literal, comment or template] */
    private static function texts(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = substr($file->getPathname(), strlen($root) + 1);
            $ext = $file->getExtension();
            if ($ext === 'tpl') {
                $out[] = [$rel, (string) file_get_contents($file->getPathname())];
            } elseif ($ext === 'php') {
                foreach (token_get_all((string) file_get_contents($file->getPathname())) as $tok) {
                    if (is_array($tok) && in_array($tok[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                        $out[] = [$rel . ':' . $tok[2], $tok[1]];
                    }
                }
            }
        }
        return $out;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2) . '/includes/modules/Hosting/maxiofs';
    }

    public function testModuleFilesContainNoFrenchAccentedLetter(): void
    {
        $root = self::root();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        $offenders = [];
        foreach ($it as $file) {
            if (!in_array($file->getExtension(), ['php', 'tpl'], true)) {
                continue;
            }
            $checked++;
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match(self::ACCENTS, $line)) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($n + 1);
                }
            }
        }
        $this->assertGreaterThan(10, $checked);
        $this->assertSame([], $offenders, 'French accented letters found');
    }

    public function testModuleStringsAndCommentsContainNoCommonFrenchWord(): void
    {
        $texts = self::texts(self::root());
        $this->assertGreaterThan(100, count($texts));
        $offenders = [];
        foreach ($texts as [$where, $text]) {
            if (preg_match(self::FRENCH_WORDS, $text, $m) === 1) {
                $offenders[] = $where . ' (' . $m[1] . ')';
            }
        }
        $this->assertSame([], $offenders, 'French words found');
    }

    public function testFrenchWordCheckDetectsFrenchAndSparesEnglish(): void
    {
        $this->assertSame(1, preg_match(self::FRENCH_WORDS, 'MaxIOFS injoignable'));
        $this->assertSame(1, preg_match(self::FRENCH_WORDS, 'Nombre maximal de buckets'));
        $this->assertSame(0, preg_match(self::FRENCH_WORDS, 'Non-numeric HostBill service id'));
        $this->assertSame(0, preg_match(self::FRENCH_WORDS, 'Maximum number of buckets'));
        $this->assertSame(1, preg_match(self::FRENCH_WORDS, 'URL API console (ex. https://s3-console.example.com)'));
    }

    public function testUserMessagePrefixesAreEnglish(): void
    {
        $expected = [
            MaxiofsError::QUOTA => 'MaxIOFS quota reached',
            MaxiofsError::CONFLICT => 'MaxIOFS conflict',
            MaxiofsError::NETWORK => 'MaxIOFS unreachable',
        ];
        foreach ($expected as $type => $prefix) {
            $this->assertSame($prefix . ' — boom', (new MaxiofsError($type, 'boom'))->userMessage());
        }
    }
}
