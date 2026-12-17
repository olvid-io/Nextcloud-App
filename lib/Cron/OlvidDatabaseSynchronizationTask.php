<?php

namespace OCA\Olvid\Cron;

use Exception;
use OCA\Olvid\Api\Constants;
use OCA\Olvid\Utils\Context\OlvidContext;
use OCA\Olvid\Utils\Context\SignatureType;
use OCA\Olvid\Utils\RandomUtil;
use Psr\Log\LoggerInterface;

/*
 * This task check elements in database correspond to elements in Nextcloud database.
 */
class OlvidDatabaseSynchronizationTask {
	public function __construct(
		private readonly OlvidContext $context,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	public function run(): void {
		$this->logger->info('OlvidDatabaseSynchronizationTask: task start');

		// delete olvid users if there is no associated nextcloud user
		$this->syncAndValidateOlvidUsers();

		// delete olvid group if there is no associated nextcloud user
		$this->syncAndValidateOlvidGroups();

		// delete olvid data if they are not referenced anymore
		$this->syncAndValidateOlvidData();

		// OlvidRevocation, OlvidGroupDeletion, OlvidGroupKicked clean expired elements
		// (elements older than DEFAULT_REVOCATION_LISTS_MAX_AGE_MILLIS)
		$this->expireTables();

		$this->logger->info('OlvidDatabaseSynchronizationTask: task end');
	}

	/**
	 * @throws \OCP\DB\Exception
	 */
	private function syncAndValidateOlvidUsers(): void {
		// retrieve users from olvid and nextcloud
		$allOlvidUsers = $this->context->db->user->getAll();

		/*
		 * Check all Olvid users have an associated nextcloud user, or delete it
		 */
		foreach ($allOlvidUsers as $olvidUser) {
			if (!$this->context->nextcloud->userManager->userExists($olvidUser->getUserId())) {
				try {
					$userId = $olvidUser->getUserId();
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found user with no Nextcloud user: ' . $userId);
					$this->context->db->user->delete($olvidUser);
				} catch (Exception $e) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: cannot delete user', ['exception' => $e]);
				}
			}
		}

		/*
		 * Check user field validity depending on there Olvid status
		 */
		foreach ($allOlvidUsers as $olvidUser) {
			$userId = $olvidUser->getUserId();
			// user registered its identity
			if ($olvidUser->hasIdentity()) {
				// re-compute user details if user does not have it
				if (!$olvidUser->getSignedDetails()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found enabled user with no signed details: ' . $userId);
					$jsonUserDetails = $olvidUser->computeJsonUserDetails();
					$olvidUser->setSignedDetails($this->context->signatory->sign($jsonUserDetails->jsonSerialize(), SignatureType::TYPE_USER_DETAILS));
				}
				// else check user details signature is valid
				else {
					$verified = false;
					try {
						$verified = (bool)($this->context->signatory->verify($olvidUser->getSignedDetails(), SignatureType::TYPE_USER_DETAILS));
					} catch (Exception) {
					}

					if (!$verified) {
						$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: cannot parse signed user details, re-computing them: ' . $userId);
						$jsonUserDetails = $olvidUser->computeJsonUserDetails();
						$olvidUser->setSignedDetails($this->context->signatory->sign($jsonUserDetails->jsonSerialize(), SignatureType::TYPE_USER_DETAILS));
					}
				}

				// set a nonce if necessary
				if (!$olvidUser->getNonce()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found enabled user with no nonce: ' . $userId);
					$olvidUser->setNonce(RandomUtil::uuid_create());
				}

				// request a license key if necessary
				if (!$olvidUser->getApiKey()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found enabled user with no license key: ' . $userId);
					$olvidUser->setApiKey($this->context->olvidServer->requestNewLicenseKeyNoFail());
				}
			}
			// user DO NOT registered its identity
			else {
				// user is not supposed to have signed details
				if ($olvidUser->getSignedDetails()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found a disabled user with signed details: ' . $userId);
					$olvidUser->setSignedDetails(null);
				}

				// user is not supposed to have a nonce
				if ($olvidUser->getNonce()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found a disabled user with a nonce: ' . $userId);
					$olvidUser->setNonce(null);
				}

				// revoke license key
				if ($olvidUser->getApiKey()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found a disabled user with a license key: ' . $userId);
					$this->context->olvidServer->revokeLicenseKeyNoFail($olvidUser->getApiKey());
					$olvidUser->setApiKey(null);
				}
			}

			if (count($olvidUser->getUpdatedFields()) > 0) {
				try {
					$this->context->db->user->update($olvidUser);
				} catch (Exception $e) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: cannot update user: ' . $userId, ['exception' => $e]);
				}
			}
		}
	}

	private function syncAndValidateOlvidGroups(): void {
		try {
			// retrieve groups from olvid and nextcloud
			$allOlvidGroups = $this->context->db->group->getAll();
			$allNextcloudGroups = $this->context->nextcloud->groupManager->getAll();
		} catch (Exception $exception) {
			$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: cannot load db data', ['exception' => $exception]);
			return;
		}

		/*
		 * Check all Olvid groups have an associated nextcloud group, or delete it
		 */
		$nextcloudGroupMap = array_combine(array_map(fn ($group) => $group->getGID(), $allNextcloudGroups), $allNextcloudGroups);
		foreach ($allOlvidGroups as $olvidGroup) {
			if (!array_key_exists($olvidGroup->getGroupId(), $nextcloudGroupMap)) {
				try {
					$groupId = $olvidGroup->getGroupId();
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidUsers: found a group with no Nextcloud group: ' . $groupId);
					$this->context->db->group->delete($olvidGroup);
				} catch (Exception $e) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: cannot delete group', ['exception' => $e]);
				}
			}
		}

		/*
		 * Check group field validity depending on there Olvid status
		 */
		foreach ($allOlvidGroups as $olvidGroup) {
			$groupId = $olvidGroup->getGroupId();
			$nextcloudGroup = $nextcloudGroupMap[$groupId];

			// group is enabled in Olvid
			if ($olvidGroup->getEnabled()) {
				// group must have an olvid bytes group uid
				if (!$olvidGroup->getBytesGroupUid()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: found an enabled group with no uid: ' . $groupId);
					$olvidGroup->setBytesGroupUid(RandomUtil::random_bytes(Constants::UID_SIZE));
				}

				// group must have a signed blob
				if (!$olvidGroup->getSignedGroupBlob()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: found an enabled group with no blob: ' . $groupId);
					try {
						$jsonGroupBlob = $olvidGroup->computeBlob($this->context->nextcloud->groupManager->getNextcloudGroupMemberIds($nextcloudGroup), $this->context);
						$signedBlob = $this->context->signatory->sign($jsonGroupBlob->jsonSerialize(), SignatureType::TYPE_GROUP_BLOB);
						$olvidGroup->setSignedGroupBlob($signedBlob);
					} catch (Exception $e) {
						$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: cannot compute group blob : ' . $groupId, ['exception' => $e]);
					}
				}

				// group must have a push topic
				if (!$olvidGroup->getPushTopic()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: found an enabled group with no push topic: ' . $groupId);
					try {
						$olvidGroup->setPushTopic($this->context->olvidServer->requestNewPushTopic());
					} catch (Exception $e) {
						$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: cannot request new push topic : ' . $groupId, ['exception' => $e]);
					}
				}
			}
			// group is disabled
			else {
				// $bytesGroupUid: always keep this field, to re-use existing group if re-enabling it

				// group is not supposed to have a signed blob
				if ($olvidGroup->getSignedGroupBlob()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: found a disabled group with a blob: ' . $groupId);
					$olvidGroup->setSignedGroupBlob(null);
				}

				// group is not supposed to have a push topic
				if ($olvidGroup->getPushTopic()) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: found a disabled group with a push topic: ' . $groupId);
					$this->context->olvidServer->revokePushTopicNoFail($olvidGroup->getPushTopic());
					$olvidGroup->setPushTopic(null);
				}
			}

			if (count($olvidGroup->getUpdatedFields()) > 0) {
				try {
					$this->context->db->group->update($olvidGroup);
				} catch (Exception $e) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidGroups: cannot update group: ' . $groupId, ['exception' => $e]);
				}
			}
		}
	}

	private function syncAndValidateOlvidData(): void {
		try {
			$allOlvidData = $this->context->db->data->getAll();
			$olvidGroupsWithPhoto = $this->context->db->group->getGroupsWithPhoto();
			$olvidGroupByDataUidMap = [];
			foreach ($olvidGroupsWithPhoto as $olvidGroup) {
				$bytesPhotoUid = $olvidGroup->getBytesGroupPhotoUid();
				if ($bytesPhotoUid !== null) {
					$olvidGroupByDataUidMap[$bytesPhotoUid] = $olvidGroup;
				}
			}
		} catch (Exception $exception) {
			$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidData: cannot load db data', ['exception' => $exception]);
			return;
		}

		foreach ($allOlvidData as $olvidData) {
			if (!array_key_exists($olvidData->getBytesDataUid(), $olvidGroupByDataUidMap)) {
				$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidData: deleting orphan olvid data: ' . $olvidData->getBytesDataUid());
				try {
					$this->context->db->data->delete($olvidData);
				} catch (Exception $exception) {
					$this->logger->error('OlvidDatabaseSynchronizationTask: syncAndValidateOlvidData: cannot delete olvid data: ' . $olvidData->getBytesDataUid(), ['exception' => $exception]);
				}
			}
		}
	}

	private function expireTables(): void {
		try {
			$this->context->db->revocation->deleteExpiredElements();
		} catch (Exception $exception) {
			$this->logger->error('OlvidDatabaseSynchronizationTask: expireTables: cannot clean revocations', ['exception' => $exception]);
		}

		try {
			$this->context->db->groupKicked->deleteExpiredElements();
		} catch (Exception $exception) {
			$this->logger->error('OlvidDatabaseSynchronizationTask: expireTables: cannot clean group kick', ['exception' => $exception]);
		}

		try {
			$this->context->db->groupDeletion->deleteExpiredElements();
		} catch (Exception $exception) {
			$this->logger->error('OlvidDatabaseSynchronizationTask: expireTables: cannot clean group deletion', ['exception' => $exception]);
		}
	}
}
