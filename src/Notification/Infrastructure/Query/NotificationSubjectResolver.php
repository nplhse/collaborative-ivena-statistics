<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Query;

use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Application\Publishing\NotificationRequest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fills the name of the account a notification is about when it is read (ADR 052, section 10). Notifications store
 * the account id as `subjectUserId` instead of a copy of the username, so a renamed account shows its current name and
 * a removed one shows "Deleted user". One query per list of entries.
 *
 * Entries written before the switch still carry a stored `username` and no id; they are shown as stored until the
 * notification retention removes them.
 */
final readonly class NotificationSubjectResolver
{
    /** Parameter with the id of the account a notification is about. */
    public const string SUBJECT_PARAMETER = NotificationRequest::SUBJECT_USER_ID;

    /** Parameter the translations use for the account's name. */
    public const string NAME_PARAMETER = 'username';

    public function __construct(
        private Connection $connection,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<InboxEntry> $entries
     * @param string|null      $locale  language of "Deleted user"; null for the current request
     *
     * @return list<InboxEntry>
     */
    public function resolve(array $entries, ?string $locale = null): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $id = $this->subjectId($entry);
            if (null !== $id) {
                $ids[$id] = $id;
            }
        }

        if ([] === $ids) {
            return $entries;
        }

        $names = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, username FROM "user" WHERE id IN (:ids) AND deleted_at IS NULL',
            ['ids' => array_values($ids)],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $names[(int) $row['id']] = (string) $row['username'];
        }

        $deletedUser = null;
        $resolved = [];
        foreach ($entries as $entry) {
            $id = $this->subjectId($entry);
            if (null === $id) {
                $resolved[] = $entry;

                continue;
            }

            $name = $names[$id] ?? ($deletedUser ??= $this->translator->trans('user.deleted_user', [], 'user', $locale));
            $resolved[] = new InboxEntry(
                id: $entry->id,
                type: $entry->type,
                translationDomain: $entry->translationDomain,
                titleKey: $entry->titleKey,
                messageKey: $entry->messageKey,
                parameters: [...$entry->parameters, self::NAME_PARAMETER => $name],
                actionRoute: $entry->actionRoute,
                actionParameters: $entry->actionParameters,
                accessScope: $entry->accessScope,
                scopeReferenceId: $entry->scopeReferenceId,
                requiredRole: $entry->requiredRole,
                createdAt: $entry->createdAt,
                readAt: $entry->readAt,
            );
        }

        return $resolved;
    }

    private function subjectId(InboxEntry $entry): ?int
    {
        $id = $entry->parameters[self::SUBJECT_PARAMETER] ?? null;

        return \is_int($id) || (\is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
