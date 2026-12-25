<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

use App\Common\Time;
use PDO;
use Twig\Environment;

/** Texte et HTML d'une lettre dans une langue, avec des adresses absolues et le lien de désabonnement. */
final class LetterRenderer
{
    public function __construct(private Environment $twig, private PDO $pdo, private string $appUrl)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    /**
     * @param array<string, mixed> $edition
     * @param list<array<string, mixed>> $articles
     * @return array{subject: string, text: string, html: string}
     */
    public function render(array $edition, string $lang, array $articles, string $unsubscribeUrl): array
    {
        $en = $lang === 'en';
        $day = Time::local($edition['send_at'] ?? null, $en ? 'F j, Y' : 'd/m/Y');
        if ($edition['kind'] === 'matin') {
            $title = $en ? 'The morning briefing' : 'La lettre du matin';
        } else {
            $stmt = $this->pdo->prepare('SELECT ' . ($en ? 'name_en' : 'name_fr') . ' FROM sections WHERE id = ?');
            $stmt->execute([$edition['section_id']]);
            $title = (string) $stmt->fetchColumn();
            $title = $en ? "$title: the latest stories" : "$title : les derniers articles";
        }
        $data = [
            'lang' => $lang,
            'title' => $title,
            'day' => $day,
            'intro' => (string) ($en ? $edition['intro_en'] : $edition['intro_fr']),
            'articles' => array_map(fn ($a) => $a + ['absolute_url' => $this->appUrl . $a['url']], $articles),
            'unsubscribe_url' => $unsubscribeUrl,
            'home_url' => $this->appUrl . ($en ? '/en/' : '/'),
        ];

        return [
            'subject' => $day !== '' ? "$title · $day" : $title,
            'text' => $this->twig->render('emails/lettre.txt.twig', $data),
            'html' => $this->twig->render('emails/lettre.html.twig', $data),
        ];
    }
}
