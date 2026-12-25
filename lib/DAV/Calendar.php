<?php

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\DAV;

use OCA\DAV\CalDAV\Integration\ExternalCalendar;
use OCA\DAV\CalDAV\Plugin;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Board;
use OCA\Deck\Db\CalendarSyncStore;
use Sabre\CalDAV\CalendarQueryValidator;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Sync\ISyncCollection;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Reader;

class Calendar extends ExternalCalendar implements ISyncCollection {

	/** @var string */
	private $principalUri;
	/** @var array<string, CalendarObject>|null */
	private ?array $children = null;
	/** @var DeckCalendarBackend */
	private $backend;
	/** @var Board */
	private $board;

	public function __construct(string $principalUri, string $calendarUri, Board $board, DeckCalendarBackend $backend, private CalendarSyncStore $syncStore) {
		parent::__construct('deck', $calendarUri);

		$this->backend = $backend;
		$this->board = $board;

		$this->principalUri = $principalUri;
	}

	public function getOwner() {
		return $this->principalUri;
	}

	public function getACL() {
		// the calendar should always have the read and the write-properties permissions
		// write-properties is needed to allow the user to toggle the visibility of shared deck calendars
		$acl = [
			[
				'privilege' => '{DAV:}read',
				'principal' => $this->getOwner(),
				'protected' => true,
			],
			[
				'privilege' => '{DAV:}write-properties',
				'principal' => $this->getOwner(),
				'protected' => true,
			]
		];

		return $acl;
	}

	public function setACL(array $acl) {
		throw new Forbidden('Setting ACL is not supported on this node');
	}

	public function getSupportedPrivilegeSet() {
		return null;
	}

	public function calendarQuery(array $filters) {
		$result = [];
		$objects = $this->getChildren();

		foreach ($objects as $object) {
			if ($this->validateFilterForObject($object, $filters)) {
				$result[] = $object->getName();
			}
		}

		return $result;
	}

	protected function validateFilterForObject($object, array $filters) {
		$vObject = Reader::read($object->get());

		$validator = new CalendarQueryValidator();
		$result = $validator->validate($vObject, $filters);

		// Destroy circular references so PHP will GC the object.
		$vObject->destroy();

		return $result;
	}

	public function createFile($name, $data = null) {
		throw new Forbidden('Creating a new entry is not implemented');
	}

	public function getChild($name) {
		return $this->getChildrenByName()[$name] ?? throw new NotFound('Node not found');
	}

	public function getChildren() {
		return array_values($this->getChildrenByName());
	}

	/** @return array<string, CalendarObject> */
	private function getChildrenByName(): array {
		if ($this->children !== null) {
			return $this->children;
		}
		$children = [];
		foreach ($this->backend->getChildren($this->board->getId()) as $item) {
			$name = $item->getCalendarPrefix() . '-' . $item->getId() . '.ics';
			$children[$name] = new CalendarObject($this, $name, $item);
		}
		return $this->children = $children;
	}

	public function childExists($name) {
		return isset($this->getChildrenByName()[$name]);
	}

	public function getSyncToken(): string {
		$scope = $this->getSyncScope();
		return $this->saveSnapshot($scope, $this->getSnapshot());
	}

	public function getChanges($syncToken, $syncLevel, $limit = null): ?array {
		if ($limit !== null && $limit < 1) {
			throw new BadRequest('Sync limit must be positive');
		}
		$scope = $this->getSyncScope();
		$previous = $syncToken === null ? [] : $this->syncStore->get($scope, $syncToken);
		if ($previous === null) {
			return null;
		}

		$current = $this->getSnapshot();
		$changes = [
			'added' => array_keys(array_diff_key($current, $previous)),
			'modified' => array_keys(array_diff_assoc(array_intersect_key($current, $previous), $previous)),
			'deleted' => array_keys(array_diff_key($previous, $current)),
		];
		if ($limit !== null && array_sum(array_map('count', $changes)) > $limit) {
			// A continuation token represents only the changes returned on this page.
			foreach ($changes as &$names) {
				$names = array_slice($names, 0, $limit);
				$limit -= count($names);
			}
			unset($names);
			$current = array_replace(
				array_diff_key($previous, array_flip($changes['deleted'])),
				array_intersect_key($current, array_flip(array_merge($changes['added'], $changes['modified']))),
			);
			$changes['result_truncated'] = true;
		}
		$changes['syncToken'] = $this->saveSnapshot($scope, $current);
		return $changes;
	}

	private function getSyncScope(): string {
		if (!$this->backend->checkBoardPermission($this->board->getId(), Acl::PERMISSION_READ)) {
			throw new Forbidden('No permission to read this board');
		}
		return hash('sha256', json_encode([$this->principalUri, $this->board->getId()], JSON_THROW_ON_ERROR));
	}

	/** @return array<string, string> */
	private function getSnapshot(): array {
		$snapshot = array_map(static fn (CalendarObject $object): string => $object->getETag(), $this->getChildrenByName());
		ksort($snapshot);
		return $snapshot;
	}

	/** @param array<string, string> $snapshot */
	private function saveSnapshot(string $scope, array $snapshot): string {
		ksort($snapshot);
		$token = hash('sha256', $scope . json_encode($snapshot, JSON_THROW_ON_ERROR));
		$this->syncStore->save($scope, $token, $snapshot);
		return $token;
	}

	public function delete() {
		throw new Forbidden('Deleting an entry is not implemented');
	}

	public function getLastModified() {
		return $this->board->getLastModified();
	}

	public function getGroup() {
		return [];
	}

	public function propPatch(PropPatch $propPatch) {
		$properties = [
			'{DAV:}displayname',
			'{http://apple.com/ns/ical/}calendar-color'
		];
		$propPatch->handle($properties, function ($properties) {
			foreach ($properties as $key => $value) {
				switch ($key) {
					case '{DAV:}displayname':
						if (!$this->backend->checkBoardPermission($this->board->getId(), Acl::PERMISSION_MANAGE)) {
							throw new Forbidden('no permission to change the displayname');
						}
						if (mb_strpos($value, 'Deck: ') === 0) {
							$value = mb_substr($value, strlen('Deck: '));
						}
						$this->board->setTitle($value);
						break;
					case '{http://apple.com/ns/ical/}calendar-color':
						if (!$this->backend->checkBoardPermission($this->board->getId(), Acl::PERMISSION_MANAGE)) {
							throw new Forbidden('no permission to change the calendar color');
						}
						$color = substr($value, 1, 6);
						if (!preg_match('/[a-f0-9]{6}/i', $color)) {
							throw new InvalidDataException('No valid color provided');
						}
						$this->board->setColor($color);
						break;
				}
			}
			return $this->backend->updateBoard($this->board);
		});
		// We can just return here and let oc_properties handle everything
	}

	/**
	 * @inheritDoc
	 */
	public function getProperties($properties) {
		return [
			'{DAV:}displayname' => 'Deck: ' . ($this->board ? $this->board->getTitle() : 'no board object provided'),
			'{http://apple.com/ns/ical/}calendar-color' => '#' . $this->board->getColor(),
			'{' . Plugin::NS_CALDAV . '}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VTODO']),
		];
	}
}
