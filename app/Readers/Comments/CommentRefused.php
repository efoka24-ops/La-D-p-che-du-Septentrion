<?php

declare(strict_types=1);

namespace App\Readers\Comments;

/** Commentaire ou signalement refusé, avec un message dans la langue du lecteur. */
final class CommentRefused extends \DomainException
{
    private const MESSAGES = [
        'login' => ['Connectez-vous pour commenter.', 'Sign in to comment.'],
        'verify' => ['Vérifiez votre e-mail et votre numéro de téléphone avant de commenter.', 'Verify your e-mail and phone number before commenting.'],
        'closed' => ['Les commentaires sont fermés pour cet article.', 'Comments are closed for this article.'],
        'empty' => ['Écrivez votre commentaire.', 'Write your comment.'],
        'too_long' => ['Votre commentaire dépasse 2 000 caractères.', 'Your comment is longer than 2,000 characters.'],
        'robot' => ['Le formulaire n’a pas pu être vérifié : rechargez la page et recommencez.', 'The form could not be checked: reload the page and try again.'],
        'too_fast' => ['Patientez un peu avant de commenter à nouveau.', 'Please wait a moment before commenting again.'],
        'not_found' => ['Ce commentaire n’existe pas.', 'This comment does not exist.'],
        'forbidden' => ['Vous n’avez pas le droit de modérer les commentaires.', 'You are not allowed to moderate comments.'],
    ];

    public function __construct(public readonly string $reason, int $code = 422)
    {
        parent::__construct(self::MESSAGES[$reason][0] ?? $reason, $code);
    }

    public function messageIn(string $lang): string
    {
        return self::MESSAGES[$this->reason][$lang === 'en' ? 1 : 0] ?? $this->getMessage();
    }
}
