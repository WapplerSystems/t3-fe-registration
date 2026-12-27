<?php

declare(strict_types=1);

namespace WapplerSystems\FeRegistration\Domain\Finishers;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use WapplerSystems\FeRegistration\Event\AfterRegistrationCompletionEvent;
use WapplerSystems\FeRegistration\Service\DatabaseService;
use WapplerSystems\FeRegistration\Service\FrontendLoginService;

/**
 * Registration without double opt-in (plugin setting "doubleOptIn" off): creates the fe_users row straight from the
 * submitted form and, unless the account waits for approval, logs the visitor in.
 *
 * The values take the same way as on the double opt-in path: passwords are hashed here (what
 * ConfirmationRequestFinisher does before it stores them), DatabaseService::createFeUser() maps them onto fe_users
 * columns and writes storage folder, user groups and username from the plugin settings, never from the submission.
 * RegistrationController::newAction() passes those settings as the finisher option "settings".
 */
class RegisterFeUserFinisher extends AbstractFinisher implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var array
     */
    protected $defaultOptions = [
        'settings' => [],
    ];

    public function __construct(
        readonly DatabaseService $databaseService,
        readonly FrontendLoginService $frontendLoginService,
        readonly PasswordHashFactory $passwordHashFactory,
        readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    protected function executeInternal()
    {
        $settings = is_array($this->options['settings'] ?? null) ? $this->options['settings'] : [];
        if (empty($settings['feUserStoragePid']) || empty($settings['identifierFieldName'])) {
            throw new \RuntimeException('RegisterFeUser finisher needs the plugin settings feUserStoragePid and identifierFieldName', 1798400002);
        }

        $formRuntime = $this->finisherContext->getFormRuntime();
        $formValues = $this->finisherContext->getFormValues();
        $hashInstance = $this->passwordHashFactory->getDefaultHashInstance('FE');

        $values = [];
        foreach ($formValues as $identifier => $value) {
            $element = $formRuntime->getFormDefinition()->getElementByIdentifier((string)$identifier);
            if ($element !== null && in_array($element->getType(), ['Password', 'AdvancedPassword'], true) && is_string($value) && $value !== '') {
                $value = $hashInstance->getHashedPassword($value);
            }
            $values[$identifier] = $value;
        }
        $emailFieldName = (string)($settings['emailFieldName'] ?? '');
        if (($values['email'] ?? '') === '' && $emailFieldName !== '' && is_string($values[$emailFieldName] ?? null)) {
            $values['email'] = $values[$emailFieldName];
        }
        $mustBeApproved = (int)($settings['feUserMustConfirmed'] ?? 0) === 1;
        $values['disable'] = $mustBeApproved ? 1 : 0;

        $row = $this->databaseService->createFeUser($values, $settings, $created);
        if (!$created) {
            // The form validates the username against existing accounts, so this is a race between two submissions.
            // The existing account stays untouched, and nobody gets logged into it.
            $formRuntime->getFormDefinition()->setRenderingOption('user', ['username' => (string)($row['username'] ?? '')]);
            return;
        }

        $this->logger?->info('Registration without double opt-in: fe_user created', ['uid' => $row['uid'] ?? null]);
        $formRuntime->getFormDefinition()->setRenderingOption('user', ['username' => (string)$row['username']]);

        $this->eventDispatcher->dispatch(new AfterRegistrationCompletionEvent($row, $values, $settings));

        if (!$mustBeApproved && (int)($settings['loginAfterRegistration'] ?? 1) === 1) {
            $user = $this->databaseService->getFeUser((int)$row['uid']);
            if ($user !== false) {
                $this->frontendLoginService->login($this->finisherContext->getRequest(), $user);
            }
        }
    }
}
