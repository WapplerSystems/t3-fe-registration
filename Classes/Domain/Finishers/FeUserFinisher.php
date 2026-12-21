<?php
namespace WapplerSystems\FeRegistration\Domain\Finishers;


use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Domain\Model\FileReference;
use TYPO3\CMS\Form\Domain\Finishers\Exception\FinisherException;
use WapplerSystems\FeRegistration\Event\FeUserDatabaseDataEvent;

/**
 * Finisher to save form values to fe_users table
 */
class FeUserFinisher extends \TYPO3\CMS\Form\Domain\Finishers\SaveToDatabaseFinisher implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var array
     */
    protected $defaultOptions = [
        'whereClause' => [],
        'mapping' => [],
        'pid' => null,
        'dataProcessors' => []
    ];


    /**
     * Executes this finisher
     * @see AbstractFinisher::execute()
     *
     * @throws FinisherException
     */
    protected function executeInternal(): void
    {
        $this->process(0);
    }

    /**
     * Perform the current database operation
     *
     * @param int $iterationCount
     */
    protected function process(int $iterationCount): void
    {
        $this->throwExceptionOnInconsistentConfiguration();

        $table = 'fe_users';
        $mappingValues = $this->parseOption('mapping');


        $this->databaseConnection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable($table);

        $databaseData = [];

        $databaseData['pid'] = $this->parseOption('pid');
        $databaseData['tstamp'] = time();


        $databaseData = array_merge($databaseData, $mappingValues);

        $eventDispatcher = GeneralUtility::makeInstance(EventDispatcher::class);
        $event = new FeUserDatabaseDataEvent($databaseData);
        $event = $eventDispatcher->dispatch($event);
        $databaseData = $event->getDatabaseData();

        // `uid` must never select the record to write: it can come from the
        // backend-configurable `mapping` option or from a FeUserDatabaseDataEvent
        // listener. Which row gets written is decided solely by the lookup below.
        unset($databaseData['uid']);

        $storagePid = (int)$databaseData['pid'];
        $username = (string)($databaseData['username'] ?? '');
        $existingUser = $username !== '' ? $this->findExistingUser($username, $storagePid) : false;

        if ($existingUser !== false) {
            $existingUid = (int)$existingUser['uid'];

            // An existing account is only updated for its owner, i.e. when the
            // logged-in frontend user is that very record.
            if ($existingUid > 0 && $this->getLoggedInFrontendUserId() === $existingUid) {
                $this->databaseConnection->update(
                    $table,
                    $databaseData,
                    ['uid' => $existingUid]
                );
                $databaseData['uid'] = $existingUid;
                $this->finisherContext->getFormRuntime()->getFormDefinition()->setRenderingOption('user', $databaseData);
                return;
            }

            // Same as DatabaseService::createFeUser(): leave the existing account
            // untouched and do not create a second one with the same username.
            $this->logger?->warning(
                'FeUser finisher did not write: an account with the submitted username already exists and does not belong to the current frontend user.',
                [
                    'existingUid' => $existingUid,
                    'pid' => $storagePid,
                    'form' => $this->finisherContext->getFormRuntime()->getFormDefinition()->getIdentifier(),
                ]
            );
            // Expose only what the submitter entered — never the stored row.
            $this->finisherContext->getFormRuntime()->getFormDefinition()->setRenderingOption(
                'user',
                ['username' => $username]
            );
            return;
        }

        $databaseData['crdate'] = time();
        try {
            $this->databaseConnection->insert($table, $databaseData);
            $databaseData['uid'] = (int)$this->databaseConnection->lastInsertId($table);
        } catch (\Exception $e) {
            $this->logger?->error('Failed to create fe_user', [
                'username' => $databaseData['username'] ?? '',
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->finisherContext->getFormRuntime()->getFormDefinition()->setRenderingOption('user', $databaseData);
    }


    /**
     * Look up an account with this username in the finisher's storage folder —
     * the same folder a new record would be inserted into.
     *
     * Disabled, hidden and time-restricted accounts still occupy the username
     * (e.g. accounts waiting for approval); soft-deleted ones do not.
     *
     * @return array{uid: int|string}|false
     */
    protected function findExistingUser(string $username, int $pid): array|false
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('fe_users');
        $queryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        return $queryBuilder
            ->select('uid')
            ->from('fe_users')
            ->where(
                $queryBuilder->expr()->eq('username', $queryBuilder->createNamedParameter($username)),
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER))
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
    }

    /**
     * uid of the logged-in frontend user, 0 if nobody is logged in.
     */
    protected function getLoggedInFrontendUserId(): int
    {
        $context = GeneralUtility::makeInstance(Context::class);
        if (!(bool)$context->getPropertyFromAspect('frontend.user', 'isLoggedIn', false)) {
            return 0;
        }
        return (int)$context->getPropertyFromAspect('frontend.user', 'id', 0);
    }

    /**
     * Prepare data for saving to database
     *
     * @param array $elementsConfiguration
     * @param array $databaseData
     * @return mixed
     */
    protected function prepareData(array $elementsConfiguration, array $databaseData): array
    {
        foreach ($this->getFormValues() as $elementIdentifier => $elementValue) {
            if (
                ($elementValue === null || $elementValue === '')
                && isset($elementsConfiguration[$elementIdentifier])
                && isset($elementsConfiguration[$elementIdentifier]['skipIfValueIsEmpty'])
                && $elementsConfiguration[$elementIdentifier]['skipIfValueIsEmpty'] === true
            ) {
                continue;
            }
            if (
                ($elementValue === null || $elementValue === '')
                && isset($elementsConfiguration[$elementIdentifier])
                && isset($elementsConfiguration[$elementIdentifier]['valueIfValueIsEmpty'])
            ) {
                $elementValue = $elementsConfiguration[$elementIdentifier]['valueIfValueIsEmpty'];
            }

            if (
                !isset($elementsConfiguration[$elementIdentifier])
                || !isset($elementsConfiguration[$elementIdentifier]['mapOnDatabaseColumn'])
            ) {
                continue;
            }

            if ($elementValue instanceof FileReference) {
                if (isset($elementsConfiguration[$elementIdentifier]['saveFileIdentifierInsteadOfUid'])) {
                    $saveFileIdentifierInsteadOfUid = (bool)$elementsConfiguration[$elementIdentifier]['saveFileIdentifierInsteadOfUid'];
                } else {
                    $saveFileIdentifierInsteadOfUid = false;
                }

                if ($saveFileIdentifierInsteadOfUid) {
                    $elementValue = $elementValue->getOriginalResource()->getCombinedIdentifier();
                } else {
                    $elementValue = $elementValue->getOriginalResource()->getProperty('uid_local');
                }
            } elseif (is_array($elementValue)) {
                $elementValue = implode(',', $elementValue);
            } elseif ($elementValue instanceof \DateTimeInterface) {
                $format = $elementsConfiguration[$elementIdentifier]['dateFormat'] ?? 'U';
                $elementValue = $elementValue->format($format);
            } elseif (isset($elementsConfiguration[$elementIdentifier]['hashPassword']) && $elementsConfiguration[$elementIdentifier]['hashPassword'] === true) {
                $hashInstance = GeneralUtility::makeInstance(PasswordHashFactory::class)->getDefaultHashInstance('FE');
                $elementValue = $hashInstance->getHashedPassword($elementValue);
            }

            $fields = explode(',',$elementsConfiguration[$elementIdentifier]['mapOnDatabaseColumn']);
            foreach ($fields as $field) {
                $databaseData[$field] = $elementValue;
            }
        }
        return $databaseData;
    }

    /**
     * Throws an exception if some inconsistent configuration
     * are detected.
     *
     * @throws FinisherException
     */
    protected function throwExceptionOnInconsistentConfiguration(): void
    {
        parent::throwExceptionOnInconsistentConfiguration();

        if (
            $this->options['pid'] === null
        ) {
            throw new FinisherException(
                'An empty option "pid" is not allowed.',
                1595979076
            );
        }
    }


}
