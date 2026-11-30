<?php

declare(strict_types=1);

namespace Drupal\marketplace_connect\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class PaymentAccountForm extends FormBase {

  public function getFormId(): string {
    return 'marketplace_connect_payment_account';
  }

  public function access(
    AccountInterface $account,
  ): AccessResultInterface {
    $seller = \Drupal::service('marketplace_seller.manager')
      ->getActiveSellerForUser((int) $account->id());

    return AccessResult::allowedIf(
      $account->isAuthenticated()
      && $account->hasPermission(
        'manage own marketplace payment account'
      )
      && $seller !== NULL
    )->cachePerUser()->setCacheMaxAge(0);
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
  ): array {
    if (!$this->access($this->currentUser())->isAllowed()) {
      throw new AccessDeniedHttpException();
    }

    $form['#cache']['max-age'] = 0;

    $form['intro'] = [
      '#markup' => $this->t(
        'Connect your payment account to receive marketplace earnings.'
      ),
    ];

    $settings = $this->config('marketplace_connect.settings');

    if (!$settings->get('enabled')) {
      $form['disabled'] = [
        '#markup' => $this->t(
          'Payment account setup is currently unavailable.'
        ),
      ];
      return $form;
    }

    $form['environment'] = [
      '#type' => 'item',
      '#title' => $this->t('Environment'),
      '#markup' => $this->t('Stripe test mode'),
    ];

    try {
      $record = \Drupal::service(
        'marketplace_connect.account_manager'
      )->getAccount($this->currentUser());
    }
    catch (\Exception $exception) {
      $form['unavailable'] = [
        '#markup' => $this->t(
          'Payment account information is temporarily unavailable.'
        ),
      ];
      return $form;
    }

    $connected = !empty($record['stripe_account_id']);

    $ready = \Drupal::service(
      'marketplace_connect.readiness_policy'
    )->isReady($record);

    $form['readiness'] = [
      '#type' => 'item',
      '#title' => $this->t('Auction publishing readiness'),
      '#markup' => $ready
        ? $this->t('Ready to publish auctions.')
        : $this->t('Complete your payment setup before publishing auctions. You can still prepare drafts.'),
    ];


    $form['status'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Requirement'),
        $this->t('Status'),
      ],
      '#rows' => [
        [
          $this->t('Connected account'),
          $connected ? $this->t('Connected') : $this->t('Not connected'),
        ],
        [
          $this->t('Details submitted'),
          !empty($record['details_submitted'])
            ? $this->t('Yes') : $this->t('Incomplete'),
        ],
        [
          $this->t('Transfers capability'),
          $record['transfers_status'] ?? 'unknown',
        ],
        [
          $this->t('Bank payouts'),
          !empty($record['payouts_enabled'])
            ? $this->t('Enabled') : $this->t('Not enabled'),
        ],
        [
          $this->t('Outstanding requirements'),
          $connected
            ? (string) $record['requirements_due_count']
            : $this->t('Not assessed'),
        ],
        [
          $this->t('Last synchronized'),
          !empty($record['last_synced'])
            ? \Drupal::service('date.formatter')->format(
                (int) $record['last_synced'], 'short'
              )
            : $this->t('Never'),
        ],
      ],
    ];

    $form['privacy'] = [
      '#markup' => $this->t(
        'Your identity and banking information are handled securely by Stripe.'
      ),
    ];

    $form['actions'] = ['#type' => 'actions'];

    $form['actions']['connect'] = [
      '#type' => 'submit',
      '#value' => $connected
        ? $this->t('Continue Stripe setup')
        : $this->t('Connect payment account'),
      '#button_type' => 'primary',
      '#submit' => ['::connect'],
    ];

    if ($connected && !empty($record['details_submitted'])) {
      $form['actions']['dashboard'] = [
        '#type' => 'submit',
        '#value' => $this->t('Open Stripe dashboard'),
        '#submit' => ['::dashboard'],
      ];
    }

    if ($connected) {
      $form['actions']['refresh'] = [
        '#type' => 'submit',
        '#value' => $this->t('Refresh account status'),
        '#submit' => ['::submitForm'],
      ];
    }

    return $form;
  }

  public function connect(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    try {
      $url = \Drupal::service(
        'marketplace_connect.account_manager'
      )->createOnboardingLink($this->currentUser());

      $parts = parse_url($url);

      if (
        ($parts['scheme'] ?? '') !== 'https'
        || ($parts['host'] ?? '') !== 'connect.stripe.com'
      ) {
        throw new \RuntimeException(
          'Unexpected onboarding destination.'
        );
      }

      $response = new TrustedRedirectResponse($url);
      $response->headers->set(
        'Cache-Control', 'private, no-store'
      );

      $form_state->setResponse($response);
    }
    catch (\Exception $exception) {
      $this->logFailure('onboarding', $exception);

      $this->messenger()->addError($this->t(
        'Unable to start Stripe onboarding. Please try again.'
      ));

      $form_state->setRedirect('marketplace_connect.payments');
    }
  }

  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    try {
      $manager = \Drupal::service(
        'marketplace_connect.account_manager'
      );

      $record = $manager->getAccount($this->currentUser());

      if (empty($record['stripe_account_id'])) {
        throw new \DomainException(
          'No connected account exists.'
        );
      }

      $manager->ensureAccount($this->currentUser());

      $this->messenger()->addStatus($this->t(
        'Payment account status refreshed.'
      ));
    }
    catch (\Exception $exception) {
      $this->logFailure('refresh', $exception);

      $this->messenger()->addError($this->t(
        'Unable to refresh payment account status.'
      ));
    }

    $form_state->setRedirect('marketplace_connect.payments');
  }

  public function dashboard(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    try {
      $url = \Drupal::service(
        'marketplace_connect.account_manager'
      )->createDashboardLink($this->currentUser());

      $parts = parse_url($url);

      if (
        ($parts['scheme'] ?? '') !== 'https'
        || !in_array(
          $parts['host'] ?? '',
          ['connect.stripe.com', 'dashboard.stripe.com'],
          TRUE,
        )
      ) {
        throw new \RuntimeException(
          'Unexpected Stripe dashboard destination.'
        );
      }

      $response = new TrustedRedirectResponse($url);

      $response->headers->set(
        'Cache-Control',
        'private, no-store'
      );

      $form_state->setResponse($response);
    }
    catch (\Exception $exception) {
      $this->logFailure('dashboard', $exception);

      $this->messenger()->addError($this->t(
        'Unable to open the Stripe dashboard.'
      ));

      $form_state->setRedirect(
        'marketplace_connect.payments'
      );
    }
  }

  private function logFailure(
    string $operation,
    \Exception $exception,
  ): void {
    \Drupal::logger('marketplace_connect')->warning(
      'Payment operation @operation failed for user @uid. Exception: @type. Stripe code: @code.',
      [
        '@operation' => $operation,
        '@uid' => $this->currentUser()->id(),
        '@type' => get_class($exception),
        '@code' => $exception instanceof \Stripe\Exception\ApiErrorException
          ? ($exception->getStripeCode() ?? 'unknown')
          : 'not_applicable',
      ]
    );
  }

}
