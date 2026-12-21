<?php

declare(strict_types=1);

namespace WapplerSystems\FeRegistration\Tests\Functional\Domain\Finishers;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Request;
use TYPO3\CMS\Form\Domain\Finishers\FinisherContext;
use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use TYPO3\CMS\Form\Domain\Runtime\FormRuntime;
use TYPO3\CMS\Form\Domain\Runtime\FormState;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WapplerSystems\FeRegistration\Domain\Finishers\FeUserFinisher;

final class FeUserFinisherTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['dashboard', 'form'];

    protected array $testExtensionsToLoad = [
        'wapplersystems/fe-registration',
    ];

    private FormDefinition $formDefinition;

    /**
     * @var list<array{level: mixed, message: string, context: array}>
     */
    private array $logRecords = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/fe_users.csv');
    }

    #[Test]
    public function anonymousSubmissionWithExistingUsernameDoesNotModifyThatAccount(): void
    {
        $this->runFinisher(10, [
            'username' => 'alice',
            'email' => 'other@example.com',
            'password' => 'NewPassword!123',
        ]);

        $row = $this->fetchUser(1);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame('stored-hash-alice', $row['password']);
        self::assertSame(1700000000, (int)$row['tstamp']);
        self::assertSame(1, $this->countUsersNamed('alice'), 'no second account may be created');

        $warnings = array_values(array_filter($this->logRecords, static fn(array $r): bool => $r['level'] === 'warning'));
        self::assertCount(1, $warnings);
        self::assertSame(1, $warnings[0]['context']['existingUid']);
        self::assertArrayNotHasKey('username', $warnings[0]['context']);
        self::assertArrayNotHasKey('email', $warnings[0]['context']);

        $user = $this->formDefinition->getRenderingOptions()['user'];
        self::assertSame(['username' => 'alice'], $user);
    }

    #[Test]
    public function submissionByADifferentLoggedInUserDoesNotModifyTheAccount(): void
    {
        $this->logInFrontendUser(3, 'carol');

        $this->runFinisher(10, [
            'username' => 'alice',
            'email' => 'other@example.com',
            'password' => 'NewPassword!123',
        ]);

        $row = $this->fetchUser(1);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame('stored-hash-alice', $row['password']);
    }

    #[Test]
    public function disabledAccountWithSameUsernameIsNeitherModifiedNorDuplicated(): void
    {
        $this->runFinisher(10, [
            'username' => 'carol',
            'email' => 'other@example.com',
            'password' => 'NewPassword!123',
        ]);

        $row = $this->fetchUser(3);
        self::assertSame('carol@example.com', $row['email']);
        self::assertSame('stored-hash-carol', $row['password']);
        self::assertSame(1, $this->countUsersNamed('carol'));
    }

    #[Test]
    public function loggedInOwnerCanUpdateTheirOwnAccount(): void
    {
        $this->logInFrontendUser(1, 'alice');

        $this->runFinisher(10, [
            'username' => 'alice',
            'email' => 'alice-new@example.com',
            'password' => 'NewPassword!123',
        ]);

        $row = $this->fetchUser(1);
        self::assertSame('alice-new@example.com', $row['email']);
        self::assertNotSame('stored-hash-alice', $row['password']);
        self::assertStringNotContainsString('NewPassword!123', $row['password'], 'password must be stored hashed');
        self::assertSame(10, (int)$row['pid']);
        self::assertSame(1, $this->countUsersNamed('alice'));
        self::assertSame(1, $this->formDefinition->getRenderingOptions()['user']['uid']);
    }

    #[Test]
    public function accountInAnotherStorageFolderIsNotTouched(): void
    {
        // bob lives in pid 20; the finisher stores into pid 10.
        $this->logInFrontendUser(2, 'bob');

        $this->runFinisher(10, [
            'username' => 'bob',
            'email' => 'bob-new@example.com',
            'password' => 'NewPassword!123',
        ]);

        $row = $this->fetchUser(2);
        self::assertSame('bob@example.com', $row['email']);
        self::assertSame('stored-hash-bob', $row['password']);
        self::assertSame(20, (int)$row['pid']);

        $created = $this->fetchUsersNamed('bob', 10);
        self::assertCount(1, $created, 'a new account is created in the configured folder instead');
        self::assertSame('bob-new@example.com', $created[0]['email']);
    }

    #[Test]
    public function newUsernameCreatesAccountInConfiguredFolder(): void
    {
        $this->runFinisher(10, [
            'username' => 'dave',
            'email' => 'dave@example.com',
            'password' => 'NewPassword!123',
        ]);

        $created = $this->fetchUsersNamed('dave', 10);
        self::assertCount(1, $created);
        self::assertSame('dave@example.com', $created[0]['email']);
        self::assertStringNotContainsString('NewPassword!123', $created[0]['password']);
    }

    /**
     * @param array<string, string> $formValues
     */
    private function runFinisher(int $pid, array $formValues): void
    {
        $this->formDefinition = new FormDefinition('fe-user-finisher-test');

        $formState = new FormState();
        foreach ($formValues as $identifier => $value) {
            $formState->setFormValue($identifier, $value);
        }

        $formRuntime = $this->createMock(FormRuntime::class);
        $formRuntime->method('getFormDefinition')->willReturn($this->formDefinition);
        $formRuntime->method('getFormState')->willReturn($formState);
        $formRuntime->method('getRenderingOptions')->willReturn([]);

        $finisher = GeneralUtility::makeInstance(FeUserFinisher::class);
        $finisher->setLogger($this->createLogger());
        $finisher->setFinisherIdentifier('FeUser');
        $finisher->setOptions([
            'pid' => $pid,
            'elements' => [
                'username' => ['mapOnDatabaseColumn' => 'username'],
                'email' => ['mapOnDatabaseColumn' => 'email'],
                'password' => ['mapOnDatabaseColumn' => 'password', 'hashPassword' => true],
            ],
        ]);

        $finisher->execute(new FinisherContext($formRuntime, $this->createMock(Request::class)));
    }

    private function logInFrontendUser(int $uid, string $username): void
    {
        $frontendUser = new FrontendUserAuthentication();
        $frontendUser->user = ['uid' => $uid, 'username' => $username];
        GeneralUtility::makeInstance(Context::class)->setAspect('frontend.user', new UserAspect($frontendUser));
    }

    private function createLogger(): AbstractLogger
    {
        $records = &$this->logRecords;
        return new class ($records) extends AbstractLogger {
            public function __construct(private array &$records) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
            }
        };
    }

    private function fetchUser(int $uid): array
    {
        $rows = $this->fetchUsers(['uid' => $uid]);
        self::assertCount(1, $rows);
        return $rows[0];
    }

    private function fetchUsersNamed(string $username, int $pid): array
    {
        return $this->fetchUsers(['username' => $username, 'pid' => $pid]);
    }

    private function countUsersNamed(string $username): int
    {
        return count($this->fetchUsers(['username' => $username]));
    }

    /**
     * Reads fe_users without any enable-field restriction, so disabled rows count too.
     *
     * @param array<string, int|string> $where
     */
    private function fetchUsers(array $where): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('fe_users');
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->select('*')->from('fe_users');
        foreach ($where as $column => $value) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq($column, $queryBuilder->createNamedParameter($value)));
        }
        return $queryBuilder->executeQuery()->fetchAllAssociative();
    }
}
