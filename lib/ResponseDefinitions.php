<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck;

/**
 * A user, group, team or federated user, as stored in an ACL entry, an assignment or an owner field.
 * Where the server has not resolved it, the field holds the plain ID instead.
 * `type` follows the ACL participant types: 0 user, 1 group, 6 federated user, 7 team.
 *
 * @psalm-type DeckParticipant = array{
 *     primaryKey: string,
 *     uid: string,
 *     displayname: ?string,
 *     type: int,
 *     remote?: string,
 *     typeString?: string,
 *     circleOwner?: mixed,
 * }
 *
 * @psalm-type DeckPermissions = array{
 *     PERMISSION_READ: bool,
 *     PERMISSION_EDIT: bool,
 *     PERMISSION_MANAGE: bool,
 *     PERMISSION_SHARE: bool,
 * }
 *
 * @psalm-type DeckAcl = array{
 *     id: int,
 *     participant: DeckParticipant|string,
 *     type: int,
 *     boardId: int,
 *     permissionEdit: bool,
 *     permissionShare: bool,
 *     permissionManage: bool,
 *     owner: bool,
 *     createdAt: int,
 *     lastModifiedAt: int,
 * }
 *
 * @psalm-type DeckLabel = array{
 *     id: int,
 *     title: string,
 *     color: string,
 *     boardId: ?int,
 *     cardId: ?int,
 *     lastModified: ?int,
 *     ETag: string,
 * }
 *
 * @psalm-type DeckAssignment = array{
 *     id: int,
 *     participant: DeckParticipant|string,
 *     cardId: int,
 *     type: int,
 * }
 *
 * @psalm-type DeckAttachment = array{
 *     id: int,
 *     cardId: int,
 *     type: string,
 *     data: string,
 *     lastModified: int,
 *     createdAt: int,
 *     createdBy: DeckParticipant|string,
 *     deletedAt: int,
 *     extendedData: array<string, mixed>|list<empty>,
 * }
 *
 * @psalm-type DeckCard = array{
 *     id: int,
 *     title: string,
 *     description: ?string,
 *     color: ?string,
 *     stackId: int,
 *     type: string,
 *     lastModified: int,
 *     lastEditor: ?string,
 *     createdAt: int,
 *     labels: ?list<DeckLabel>,
 *     assignedUsers: ?list<DeckAssignment>,
 *     attachments: list<DeckAttachment>,
 *     attachmentCount: int,
 *     owner: DeckParticipant|string,
 *     order: int,
 *     archived: bool,
 *     done: ?string,
 *     duedate: ?string,
 *     startdate: ?string,
 *     deletedAt: int,
 *     commentsUnread: int,
 *     commentsCount: int,
 *     dependentCards: ?list<array<string, mixed>>,
 *     ETag: string,
 * }
 *
 * A card with the details shown in lists across boards: its due status (0 future, 1 next, 2 now, 3 overdue) and its board.
 *
 * @psalm-type DeckCardDetails = DeckCard&array{
 *     overdue: int,
 *     boardId?: int,
 *     board?: array{id: int, title: string},
 *     referenceData: ?array<string, mixed>,
 * }
 *
 * @psalm-type DeckStack = array{
 *     id: int,
 *     title: string,
 *     boardId: int,
 *     deletedAt: int,
 *     lastModified: int,
 *     cards?: list<DeckCard>,
 *     order: int,
 *     isDoneColumn: bool,
 *     ETag: string,
 * }
 *
 * @psalm-type DeckBoard = array{
 *     id: int,
 *     title: string,
 *     owner: DeckParticipant|string,
 *     teamId: ?string,
 *     color: string,
 *     archived: bool,
 *     labels: list<DeckLabel>,
 *     acl: list<DeckAcl>,
 *     permissions: DeckPermissions|list<empty>,
 *     users: list<DeckParticipant>,
 *     shared?: int,
 *     stacks: list<DeckStack>,
 *     activeSessions: list<string>,
 *     deletedAt: int,
 *     lastModified: int,
 *     shareToken: ?string,
 *     externalId: ?int,
 *     settings: array<string, mixed>|list<empty>,
 *     ETag: string,
 * }
 *
 * @psalm-type DeckCommentMention = array{
 *     mentionId: string,
 *     mentionType: string,
 *     mentionDisplayName: string,
 * }
 *
 * @psalm-type DeckComment = array{
 *     id: int,
 *     objectId: int,
 *     message: string,
 *     actorId: string,
 *     actorType: string,
 *     actorDisplayName: string,
 *     creationDateTime: string,
 *     mentions: list<DeckCommentMention>,
 *     replyTo?: array{
 *         id: int,
 *         objectId: int,
 *         message: string,
 *         actorId: string,
 *         actorType: string,
 *         actorDisplayName: string,
 *         creationDateTime: string,
 *         mentions: list<DeckCommentMention>,
 *     },
 * }
 *
 * @psalm-type DeckConfig = array{
 *     calendar?: bool,
 *     cardDetailsInModal?: bool,
 *     cardIdBadge?: bool,
 *     stackAddCardAtTop?: bool,
 *     groupLimit?: list<array{id: string, displayname: string}>,
 *     federationEnabled?: bool,
 * }
 *
 * Upcoming cards by when they are due. A group without cards is left out.
 *
 * @psalm-type DeckUpcomingCards = array{
 *     overdue?: list<DeckCardDetails>,
 *     today?: list<DeckCardDetails>,
 *     tomorrow?: list<DeckCardDetails>,
 *     nextSevenDays?: list<DeckCardDetails>,
 *     later?: list<DeckCardDetails>,
 *     nodue?: list<DeckCardDetails>,
 * }
 *
 * @psalm-type DeckSearchResult = DeckCardDetails&array{
 *     relatedBoard: ?DeckBoard,
 *     relatedStack: ?DeckStack,
 * }
 *
 * @psalm-type DeckCapabilities = array{
 *     deck: array{
 *         version: string,
 *         canCreateBoards: bool,
 *         supportsDoneColumn: bool,
 *         apiVersions: list<string>,
 *     },
 * }
 */
class ResponseDefinitions {
}
