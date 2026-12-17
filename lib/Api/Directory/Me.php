<?php

declare(strict_types=1);

namespace OCA\Olvid\Api\Directory;

use Exception;
use OCA\Olvid\Api\Constants;
use OCA\Olvid\ResponseDefinitions;
use OCA\Olvid\Utils\Context\OlvidServer\InvalidConfigurationException;
use OCA\Olvid\Utils\Context\SignatureType;
use OCA\Olvid\Utils\RandomUtil;
use OCA\Olvid\Utils\TimeUtil;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IUser;

/**
 * @template-extends AbstractAuthenticatedDeviceApiHandler<JSONResponse<Http::STATUS_OK, OlvidDirectoryMeResponse|OlvidDirectoryApiError, array{}>>
 * @psalm-import-type OlvidDirectoryMeResponse from ResponseDefinitions
 * @psalm-import-type OlvidDirectoryApiError from ResponseDefinitions
 */
class Me extends AbstractAuthenticatedDeviceApiHandler {
	/**
	 * @throws \OCP\DB\Exception
	 * @return JSONResponse<Http::STATUS_OK, OlvidDirectoryMeResponse|OlvidDirectoryApiError, array{}>
	 */
	public function handler(array $jsonParameters, ?IUser $nextcloudUser): JSONResponse {
		// parse request (don't fail on parse error)
		try {
			$timestamp = (int)($jsonParameters[Constants::ME_REQUEST_TIMESTAMP] ?? 0);
			// $deviceUid = isset($jsonParameters[Constants::ME_REQUEST_DEVICE_UID]) ? (string)$jsonParameters[Constants::ME_REQUEST_DEVICE_UID] : null;
		} catch (Exception $exception) {
			$this->logger->warning('me: parse error: ', ['exception' => $exception]);
		}

		$currentTimestamp = TimeUtil::currentTimeMillis();
		$response = [];

		// get or create the base OlvidUser
		$olvidUser = $this->context->db->user->getOrCreate($nextcloudUser->getUID(), $nextcloudUser->getDisplayName());

		// compute user details
		$jsonUserDetails = $olvidUser->computeJsonUserDetails();

		// set or update full search string attributes
		$olvidUser->setFullSearchField($jsonUserDetails->computeFullSearchString());

		// re-sign user details (compute or refresh them, they expire every	two months)
		$signedDetails = $this->context->signatory->sign($jsonUserDetails->jsonSerialize(), SignatureType::TYPE_USER_DETAILS);
		$olvidUser->setSignedDetails($signedDetails);
		$response[Constants::ME_RESPONSE_SIGNATURE] = $signedDetails;

		// if identity was already uploaded create a license key if necessary
		if ($olvidUser->hasIdentity() && $olvidUser->getApiKey() === null) {
			// this might fail if a directory license have not been set
			try {
				$licenseKey = $this->context->olvidServer->requestNewLicenseKey();
				$olvidUser->setApiKey($licenseKey);
			} catch (InvalidConfigurationException) {
				$this->logger->error('Me: cannot create user license key: invalid configuration');
			} catch (Exception $e) {
				$this->logger->error('Me: cannot create user license key: unexpected exception', ['exception' => $e]);
			}
		}

		$response[Constants::ME_RESPONSE_API_KEY] = $olvidUser->getApiKey();

		// on first /me call create a nonce that will be used to ask server if user is still in server database if user had been logged out
		if ($olvidUser->hasIdentity()) {
			if ($olvidUser->getNonce() === null) {
				$olvidUser->setNonce(RandomUtil::uuid_create());
			}

			$response[Constants::ME_RESPONSE_NONCE] = base64_encode((string)$olvidUser->getNonce());
		}

		// update user last connection timestamp
		$olvidUser->setLastConnectionTimestamp(TimeUtil::currentTimeMillis());

		// save olvid user to database
		$this->context->db->user->update($olvidUser);

		$response[Constants::ME_RESPONSE_SERVER] = $this->context->nextcloud->appManager->getOlvidServerUrl();
		// Nextcloud app UX force you to revoke an identity before creating a new magic link, so you cannot
		$response[Constants::ME_RESPONSE_REVOCATION_ALLOWED] = false;
		// transfer restriction are not implemented
		$response[Constants::ME_RESPONSE_TRANSFER_RESTRICTED] = false;

		// TODO deprecated, delete it when possible
		$response[Constants::ME_RESPONSE_MINIMUM_BUILD_VERSIONS] = [
			Constants::ME_RESPONSE_MINIMUM_BUILD_VERSION_ANDROID_LABEL => Constants::MIN_BUILD_ANDROID,
			Constants::ME_RESPONSE_MINIMUM_BUILD_VERSION_IOS_LABEL => Constants::MIN_BUILD_IOS,
		];

		$globalPushTopic = $this->context->nextcloud->appManager->getGlobalPushTopic();
		// global push topic not set try to request one
		if (!$globalPushTopic) {
			try {
				$this->context->nextcloud->appManager->setGlobalPushTopic($this->context->olvidServer->requestNewPushTopic());
			} catch (InvalidConfigurationException) {
				$this->logger->error('Me: cannot create global push topic: invalid configuration');
			} catch (Exception $exception) {
				$this->logger->error('Me: cannot create global push topic unexpected exception', ['exception' => $exception]);
			}
		}

		$response[Constants::ME_RESPONSE_PUSH_TOPICS] = $globalPushTopic ? [$globalPushTopic] : null;

		// list every revocation since timestamp passed in request
		$signedRevocations = $this->context->db->revocation->getSinceTimestamp($timestamp);

		$response[Constants::ME_RESPONSE_SIGNED_REVOCATIONS] = $signedRevocations !== []
			? array_map(fn ($revocation) => $revocation->getSignedRevocation(), $signedRevocations)
			: null;

		$response[Constants::ME_RESPONSE_CURRENT_TIMESTAMP] = $currentTimestamp;

		return new JSONResponse($response, Http::STATUS_OK);
	}
}
