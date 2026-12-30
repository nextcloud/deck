<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class CalendarSyncStore {
	public const TABLE = 'deck_calendar_sync';
	private const TTL = 7 * 86400;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	/** @return array<string, string>|null Calendar object names and ETags */
	public function get(string $scope, string $token): ?array {
		$query = $this->db->getQueryBuilder();
		$query->select('snapshot')
			->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->andWhere($query->expr()->eq('scope', $query->createNamedParameter($scope)))
			->andWhere($query->expr()->gt('expires_at', $query->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		try {
			$snapshot = $result->fetchOne();
			return $snapshot === false ? null : json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
		} finally {
			$result->closeCursor();
		}
	}

	/** @param array<string, string> $snapshot */
	public function save(string $scope, string $token, array $snapshot): void {
		$expires = $this->time->getTime() + self::TTL;
		$query = $this->db->getQueryBuilder();
		$query->select('expires_at')
			->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)));
		$result = $query->executeQuery();
		try {
			$existing = $result->fetchOne();
		} finally {
			$result->closeCursor();
		}

		if ($existing !== false) {
			if ((int)$existing >= $expires - 86400) {
				return;
			}
			$update = $this->db->getQueryBuilder();
			$updated = $update->update(self::TABLE)
				->set('expires_at', $update->createNamedParameter($expires, IQueryBuilder::PARAM_INT))
				->where($update->expr()->eq('token', $update->createNamedParameter($token)))
				->andWhere($update->expr()->lt('expires_at', $update->createNamedParameter($expires, IQueryBuilder::PARAM_INT)))
				->executeStatement();
			if ($updated > 0) {
				return;
			}
		}

		// Expired snapshots may be removed between the lookup and update.
		$insert = $this->db->getQueryBuilder();
		try {
			$insert->insert(self::TABLE)->values([
				'token' => $insert->createNamedParameter($token),
				'scope' => $insert->createNamedParameter($scope),
				'snapshot' => $insert->createNamedParameter(json_encode($snapshot, JSON_THROW_ON_ERROR)),
				'expires_at' => $insert->createNamedParameter($expires, IQueryBuilder::PARAM_INT),
			])->executeStatement();
		} catch (Exception $e) {
			// Another request saved or refreshed the same snapshot at the same time.
			if ($e->getReason() !== Exception::REASON_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	public function deleteExpired(): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->lte('expires_at', $query->createNamedParameter($this->time->getTime(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
