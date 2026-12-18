<?php

declare(strict_types=1);

namespace OCA\Olvid\Utils\Context;

use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use OCA\Olvid\Utils\TimeUtil;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use stdClass;

enum SignatureType: string {
	case TYPE_USER_DETAILS = 'olvid-user-details';
	case TYPE_TRANSFER_PROOF = 'olvid-transfer-proof';
	case TYPE_REVOCATION = 'olvid-revocation';
	case TYPE_GROUP_BLOB = 'olvid-group-blob';
	case TYPE_GROUP_DELETION = 'olvid-group-deletion';
	case TYPE_GROUP_KICK = 'olvid-group-kick';

	// this is a nextcloud specific type for bearer tokens (default value)
	case TYPE_BEARER_TOKEN = 'JWT';
}

class OlvidContextSignatory {

	private ?string $cachedKeyId = null;

	private ?string $cachedKeyType = null;

	private ?Key $cachedPublicKey = null;

	private ?string $cachedPrivateKey = null;

	public function __construct(
		private readonly OlvidContextAppManager $appConfigManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @throws Exception
	 */
	public function verify(string $jwt, SignatureType $type): stdClass {
		$headers = new StdClass();
		$decoded = JWT::decode($jwt, $this->getCachedPublicKey(), $headers);
		// if typ is set, check its value, else ignore the check (backward compatibility)
		if (isset($headers->typ) && (!is_string($headers->typ) || $headers->typ !== $type->value)) {
			throw new Exception('Invalid jwt typ: ' . $headers->typ);
		}
		return $decoded;
	}

	// used temporarily to refresh signatures after migration to use of 'typ' field
	public function verifyIgnoreTyp(string $jwt): stdClass {
		$headers = new StdClass();
		return JWT::decode($jwt, $this->getCachedPublicKey(), $headers);
	}

	public function sign(array $jsonPayload, SignatureType $type): string {
		return JWT::encode($jsonPayload, $this->getCachedPrivateKey(), $this->getCachedKeyType(), $this->getCachedKeyId(), ['typ' => $type->value]);
	}

	/*
	 ** Bearer token sessions
	 * Bearer token are JWT, signed by server keys.
	 * To revoke a session we set a sessionRevokedBefore
	 */
	// timestamp in jwt must be in seconds !!
	public function generateBearerToken(string $userId, int $expiresInS): array {
		$now = TimeUtil::currentTimeS();
		$payload = [
			'iss' => 'olvid-nextcloud',
			'sub' => $userId,
			'iat' => $now,
			'exp' => $now + $expiresInS,
		];
		$accessToken = $this->sign($payload, SignatureType::TYPE_BEARER_TOKEN);
		return [
			'access_token' => $accessToken,
			'expires_in' => $expiresInS,
			'token_type' => 'Bearer',
			'refresh_token' => null,
		];
	}

	/**
	 * Check a bearer token is valid and was not revoked.
	 * Return IUser nextcloudUser associated to this token.
	 * @return IUser
	 * @throws Exception
	 */
	public function verifyBearerToken(string $bearerToken, OlvidContext $context): IUser {
		// decode jwt token
		$headers = new stdClass();
		$decodedToken = JWT::decode($bearerToken, $this->getCachedPublicKey(), $headers);

		// check jwt typ field
		// if typ is set, check its value, else ignore the check (backward compatibility)
		if (isset($headers->typ) && (!is_string($headers->typ) || $headers->typ !== SignatureType::TYPE_BEARER_TOKEN->value)) {
			throw new Exception('Invalid token type: ' . $headers->typ);
		}

		// check required claims are present and well typed
		if (!isset($decodedToken->sub, $decodedToken->iat, $decodedToken->exp)
			|| !is_string($decodedToken->sub)
			|| !is_int($decodedToken->iat)
			|| !is_int($decodedToken->exp)) {
			throw new Exception('Invalid token: missing or malformed claims.: ' . $bearerToken);
		}

		// check user exists (in nextcloud)
		$nextcloudUser = $context->nextcloud->userManager->get($decodedToken->sub);
		if ($nextcloudUser === null) {
			throw new Exception(sprintf("User not found: '%s'.", $decodedToken->sub));
		}

		// check user session were not revoked
		$olvidUser = $context->db->user->getByUserIdOrNull($nextcloudUser->getUID());
		// if token was issued before last revocation ignore it
		// WARN iat is in seconds, while sessionRevokedBefore is in ms
		if ($olvidUser?->getSessionRevokedBefore() !== null && $decodedToken->iat * 1000 <= $olvidUser->getSessionRevokedBefore()) {
			throw new Exception(sprintf("Session was revoked: '%s'.", $olvidUser->getUserId()));
		}

		// check user did not revoke its identity since session creation
		// (in case user was deleted and SessionRevokedBefore was unset)
		// WARN iat is in seconds, while sessionRevokedBefore is in ms
		$revocations = $context->db->revocation->getUserRevocationsSinceTimestamp($nextcloudUser->getUID(), $decodedToken->iat * 1000);
		if ($revocations !== []) {
			throw new Exception(sprintf("User identity was revoked: '%s'.", $nextcloudUser->getUID()));
		}

		return $nextcloudUser;
	}

	private function getCachedKeyId(): ?string {
		if ($this->cachedKeyId === null) {
			$this->cachedKeyId = $this->appConfigManager->getJwkKeyId();
			if ($this->cachedKeyId === null) {
				$this->logger->error('OlvidContextSignatory: JWKS not set, you must repair Olvid application: `occ maintenance:repair`');
			}
		}

		return $this->cachedKeyId;
	}

	private function getCachedKeyType(): ?string {
		if ($this->cachedKeyType === null) {
			$this->cachedKeyType = $this->appConfigManager->getJwkKeyType();
			if ($this->cachedKeyType === null) {
				$this->logger->error('OlvidContextSignatory: JWKS not set, you must repair Olvid application: `occ maintenance:repair`');
			}
		}

		return $this->cachedKeyType;
	}

	private function getCachedPublicKey(): Key {
		if ($this->cachedPublicKey === null) {
			$publicKey = $this->appConfigManager->getJwkKeyPublicKey();
			if ($publicKey === null) {
				$this->logger->error('OlvidContextSignatory: JWKS not set, you must repair Olvid application: `occ maintenance:repair`');
			}

			$this->cachedPublicKey = new Key($this->appConfigManager->getJwkKeyPublicKey(), 'ES256');
		}

		return $this->cachedPublicKey;
	}

	private function getCachedPrivateKey(): ?string {
		if ($this->cachedPrivateKey === null) {
			$this->cachedPrivateKey = $this->appConfigManager->getJwkKeyPrivateKey();
			if ($this->cachedPrivateKey === null) {
				$this->logger->error('OlvidContextSignatory: JWKS not set, you must repair Olvid application: `occ maintenance:repair`');
			}
		}

		return $this->cachedPrivateKey;
	}
}
