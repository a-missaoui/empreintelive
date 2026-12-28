<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 EMPREINTE
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Stockage des tokens OAuth COTE SERVEUR, par utilisateur Nextcloud.
 * Remplace le localStorage du navigateur utilise dans le fork :
 * les tokens ne sont plus exposes au JS (protection contre le XSS).
 *
 * Ils sont chiffres en base (ICrypto, cle derivee du secret de l'instance). Cette
 * classe est le seul point de lecture et d'ecriture.
 */

namespace OCA\EmpreinteLive\Service;

use OCA\EmpreinteLive\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;
use Throwable;
use function is_array;
use function json_decode;
use function json_encode;
use function str_starts_with;
use function time;

class TokenService {
	private const KEY = 'tokens';
	/** Marge de securite (s) avant l'expiration reelle pour declencher un refresh. */
	private const EXPIRY_LEEWAY = 30;

	public function __construct(
		private IConfig $config,
		private IUserConfig $userConfig,
		private ICrypto $crypto,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Enregistre la reponse de token de l'API EMPREINTE.
	 * Calcule expires_at (epoch secondes) a partir de expires_in.
	 *
	 * @param array<string,mixed> $token
	 */
	public function saveToken(
		string $userId,
		#[\SensitiveParameter]
		array $token,
	): void {
		$expiresIn = (int)($token['expires_in'] ?? 0);
		$data = [
			'access_token' => $token['access_token'] ?? null,
			'refresh_token' => $token['refresh_token'] ?? null,
			'token_type' => $token['token_type'] ?? 'Bearer',
			'scope' => $token['scope'] ?? null,
			'expires_at' => $expiresIn > 0 ? (time() + $expiresIn) : null,
		];
		$this->config->setUserValue($userId, Application::APP_ID, self::KEY, $this->crypto->encrypt(json_encode($data)));
	}

	/**
	 * Tokens de l'utilisateur, ou null s'il n'est pas connecte. Des tokens
	 * illisibles (secret de l'instance change, donnee abimee) valent « non connecte » :
	 * l'utilisateur se reconnecte, et la connexion les remplace.
	 *
	 * @return array<string,mixed>|null
	 */
	public function loadToken(string $userId): ?array {
		$raw = $this->config->getUserValue($userId, Application::APP_ID, self::KEY, '');
		if ($raw === '') {
			return null;
		}
		// Un token enregistre avant le chiffrement est du JSON lisible ; un token
		// chiffre est de l'hexadecimal, il ne commence jamais par une accolade.
		$legacy = str_starts_with($raw, '{');
		$json = $legacy ? $raw : $this->decrypt($raw);
		$decoded = $json !== null ? json_decode($json, true) : null;
		if (!is_array($decoded)) {
			$this->logger->warning('Tokens EMPREINTE illisibles : utilisateur considere comme non connecte', [
				'app' => Application::APP_ID,
				'user' => $userId,
			]);
			return null;
		}
		if ($legacy) {
			$this->encryptLegacy($userId, $raw);
		}
		return $decoded;
	}

	/** null si le dechiffrement echoue ; l'exception n'est pas journalisee, elle porte la donnee. */
	private function decrypt(string $raw): ?string {
		try {
			return $this->crypto->decrypt($raw);
		} catch (Throwable) {
			return null;
		}
	}

	/** Chiffre un token stocke en clair. Un echec ne deconnecte pas : nouvel essai a la lecture suivante. */
	private function encryptLegacy(
		string $userId,
		#[\SensitiveParameter]
		string $raw,
	): void {
		try {
			// Relecture en base : une autre requete a pu remplacer le token, ou
			// deconnecter l'utilisateur. On ne reecrit que ce qui n'a pas change.
			$this->forgetCache($userId);
			if ($this->config->getUserValue($userId, Application::APP_ID, self::KEY, '') === $raw) {
				$this->config->setUserValue($userId, Application::APP_ID, self::KEY, $this->crypto->encrypt($raw));
			}
		} catch (Throwable $e) {
			$this->logger->warning('Chiffrement d\'un ancien token EMPREINTE impossible', [
				'app' => Application::APP_ID,
				'user' => $userId,
				'reason' => $e::class,
			]);
		}
	}

	/**
	 * Oublie les preferences gardees en memoire pour la requete : la lecture
	 * suivante revient en base et voit ce qu'une autre requete a ecrit entre-temps.
	 */
	public function forgetCache(string $userId): void {
		$this->userConfig->clearCache($userId);
	}

	public function deleteToken(string $userId): void {
		$this->config->deleteUserValue($userId, Application::APP_ID, self::KEY);
	}

	public function hasToken(string $userId): bool {
		$token = $this->loadToken($userId);
		return $token !== null && !empty($token['access_token']);
	}

	/**
	 * Vrai uniquement si un token *scope* est present. Un simple `login` renvoie un
	 * token a scope vide, insuffisant pour les operations `live:*` : le consentement
	 * OAuth (authorize + approve) est requis pour obtenir les scopes. On distingue
	 * donc "un token existe" (hasToken) de "un token reellement utilisable"
	 * (hasScopedToken) -> sans ca, l'UI se croit connectee mais `/lives` renvoie
	 * `insufficient_scope`, sans jamais reproposer l'ecran de consentement.
	 */
	public function hasScopedToken(string $userId): bool {
		$token = $this->loadToken($userId);
		if ($token === null || empty($token['access_token'])) {
			return false;
		}
		return str_contains((string)($token['scope'] ?? ''), 'live:');
	}

	/**
	 * @param array<string,mixed> $token
	 */
	public function isExpired(array $token): bool {
		$expiresAt = $token['expires_at'] ?? null;
		if ($expiresAt === null) {
			return false;
		}
		return time() >= ((int)$expiresAt - self::EXPIRY_LEEWAY);
	}
}
