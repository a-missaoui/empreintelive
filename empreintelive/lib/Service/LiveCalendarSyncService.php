<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Reconciliation : le calendrier "EMPREINTE Live" reflete le compte connecte.
 * A la connexion, on aligne le calendrier sur la liste /lives du compte :
 *   - back-fill : on cree les evenements manquants (visios du compte sans miroir) ;
 *   - prune : on retire les evenements des AUTRES comptes (miroir local uniquement).
 *
 * Les Lives EMPREINTE ne sont JAMAIS supprimes (le prune passe par SyncGuard) :
 * chaque compte retrouve ses visios en se reconnectant, le back-fill les recree.
 * Best-effort : ne fait jamais echouer la connexion.
 *
 * Un verrou par utilisateur empeche une reconciliation lente de reecrire les
 * evenements d'un compte deconnecte, ou remplace, pendant son appel a l'API.
 */

namespace OCA\EmpreinteLive\Service;

use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Throwable;
use function md5;
use function strcasecmp;
use function strlen;
use function usleep;

class LiveCalendarSyncService {
	private const APP = 'empreintelive';
	private const LOCK_PREFIX = 'empreintelive:sync:';
	/** Longueur maximale d'une cle de verrou (colonne file_locks.key). */
	private const LOCK_KEY_MAX = 64;
	/** acquireLock() n'attend pas : quelques essais courts, puis on renonce. */
	private const LOCK_ATTEMPTS = 5;
	private const LOCK_RETRY_US = 200_000;

	public function __construct(
		private EmpreinteApiService $api,
		private CalendarEventService $calendarEvents,
		private OAuthService $oauth,
		private TokenService $tokens,
		private ILockingProvider $locks,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Aligne le calendrier "EMPREINTE Live" sur le compte connecte (best-effort).
	 * getMeetings() leve une exception en cas d'echec API -> on ne prune alors PAS
	 * (evite d'effacer des evenements sur une liste partielle/erronee).
	 */
	public function reconcile(string $userId): void {
		try {
			$account = $this->oauth->getAccountEmail($userId);
			// Avant le verrou : on ne le garde pas pendant un appel reseau.
			$lives = $this->api->getMeetings($userId);

			$keep = [];
			foreach ($lives as $live) {
				if (is_array($live) && isset($live['id'])) {
					$keep[] = (string)$live['id'];
				}
			}

			if (!$this->lock($userId)) {
				$this->logger->warning('Reconciliation calendrier EMPREINTE abandonnee : verrou occupe', [
					'app' => self::APP,
					'user' => $userId,
				]);
				return;
			}
			try {
				if (!$this->isConnectedAs($userId, $account)) {
					$this->logger->info('Reconciliation calendrier EMPREINTE abandonnee : compte deconnecte ou change', [
						'app' => self::APP,
						'user' => $userId,
					]);
					return;
				}
				$created = $this->calendarEvents->backfillMissingEvents($userId, $lives);

				// Le back-fill peut durer plus longtemps que les essais de clearAll().
				// Deconnexion entre-temps : on vide le calendrier a sa place. Autre
				// compte : sa propre reconciliation retirera ces evenements.
				$removed = 0;
				if ($this->isConnectedAs($userId, $account)) {
					$removed = $this->calendarEvents->pruneForeignEvents($userId, $keep);
				} elseif (!$this->tokens->hasScopedToken($userId)) {
					$removed = $this->calendarEvents->pruneForeignEvents($userId, []);
				}
			} finally {
				$this->unlock($userId);
			}
			if ($created > 0 || $removed > 0) {
				$this->logger->info('Reconciliation calendrier EMPREINTE : ' . $created . ' cree(s), ' . $removed . ' retire(s)', [
					'app' => self::APP,
					'user' => $userId,
				]);
			}
		} catch (Throwable $e) {
			$this->logger->warning('Echec de la reconciliation calendrier des visios', [
				'app' => self::APP,
				'exception' => $e,
			]);
		}
	}

	/**
	 * A la deconnexion : vide le calendrier "EMPREINTE Live" (miroir local
	 * uniquement). On ne garde aucun liveId -> pruneForeignEvents retire tous les
	 * evenements EMPREINTE. Les Lives cote EMPREINTE ne sont PAS supprimes (le prune
	 * passe par SyncGuard) : la reconnexion les recree par back-fill. Best-effort.
	 */
	public function clearAll(string $userId): void {
		try {
			if (!$this->lock($userId)) {
				$this->logger->warning('Calendrier EMPREINTE non vide a la deconnexion : verrou occupe', [
					'app' => self::APP,
					'user' => $userId,
				]);
				return;
			}
			try {
				$removed = $this->calendarEvents->pruneForeignEvents($userId, []);
			} finally {
				$this->unlock($userId);
			}
			if ($removed > 0) {
				$this->logger->info('Deconnexion EMPREINTE : ' . $removed . ' evenement(s) miroir retire(s)', [
					'app' => self::APP,
					'user' => $userId,
				]);
			}
		} catch (Throwable $e) {
			$this->logger->warning('Echec du nettoyage du calendrier a la deconnexion', [
				'app' => self::APP,
				'exception' => $e,
			]);
		}
	}

	/**
	 * Vrai si l'utilisateur est toujours connecte, et au meme compte EMPREINTE.
	 * hasScopedToken() et non hasToken() : une connexion en cours (login) enregistre
	 * d'abord un jeton sans droits.
	 */
	private function isConnectedAs(string $userId, string $account): bool {
		$this->tokens->forgetCache($userId);
		return $account !== ''
			&& $this->tokens->hasScopedToken($userId)
			&& strcasecmp($this->oauth->getAccountEmail($userId), $account) === 0;
	}

	private function lock(string $userId): bool {
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->locks->acquireLock($this->lockKey($userId), ILockingProvider::LOCK_EXCLUSIVE);
				return true;
			} catch (LockedException) {
				if ($attempt === self::LOCK_ATTEMPTS) {
					return false;
				}
				usleep(self::LOCK_RETRY_US);
			}
		}
	}

	private function unlock(string $userId): void {
		$this->locks->releaseLock($this->lockKey($userId), ILockingProvider::LOCK_EXCLUSIVE);
	}

	/** Un identifiant trop long pour la colonne est remplace par son empreinte. */
	private function lockKey(string $userId): string {
		$key = self::LOCK_PREFIX . $userId;
		return strlen($key) <= self::LOCK_KEY_MAX ? $key : self::LOCK_PREFIX . md5($userId);
	}
}
