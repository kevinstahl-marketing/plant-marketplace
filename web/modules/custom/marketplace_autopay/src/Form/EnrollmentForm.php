<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Url;
use Drupal\marketplace_autopay\Service\BuyerEnrollment;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class EnrollmentForm extends FormBase {

  public function __construct(private readonly BuyerEnrollment $enrollment) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('marketplace_autopay.enrollment'));
  }

  /**
   * Preserve withdrawal access even when bidding permission is removed.
   */
  public function access(AccountInterface $account): AccessResult {
    $allowed = $account->hasPermission('place marketplace bids')
      || \Drupal::database()->select('marketplace_autopay_consent', 'c')->fields('c', ['id'])
        ->condition('uid', $account->id())->condition('status', ['active', 'pending'], 'IN')
        ->range(0, 1)->execute()->fetchField();
    return AccessResult::allowedIf($account->isAuthenticated() && $allowed)->cachePerUser()->setCacheMaxAge(0);
  }

  public function getFormId(): string {
    return 'marketplace_autopay_enrollment';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache'] = ['contexts' => ['user'], 'max-age' => 0];
    $active = $this->enrollment->status('active');
    $pending = $this->enrollment->status('pending');
    $enabled = $this->config('marketplace_autopay.settings')->get('enrollment_enabled')
      && $this->currentUser()->hasPermission('place marketplace bids');
    $form['status'] = ['#type' => 'item', '#title' => $this->t('Test card enrollment'),
      '#markup' => $active ? $this->t('Card verified') : $this->t('No verified card')];
    if ($active) {
      if ($enabled && !$this->enrollment->hasCurrentAddresses()) {
        $form['status']['#markup'] = $this->t('Address verification required');
        $form['address_warning'] = ['#type' => 'item', '#plain_text' => $this->t('We could not verify your saved shipping and billing addresses. Check your address book and set up your test card again before bidding.')];
      }
      if ($enabled) {
        $form['check'] = ['#type' => 'submit', '#value' => $this->t('Check saved card with Stripe')];
      }
      $form['accepted'] = ['#type' => 'item', '#title' => $this->t('Consent accepted on @date', [
        '@date' => \Drupal::service('date.formatter')->format((int) $active['accepted'], 'short'),
      ]), '#plain_text' => $active['terms']];
      $form['changes'] = ['#plain_text' => $this->t('If your card or saved address changes, set up your card again. Existing wins may need checkout. A payment already submitted can still finish after withdrawal.')];
    }
    if (!$enabled) {
      $form['disabled'] = ['#plain_text' => $this->t('New test card setups are currently unavailable.')];
    }
    $address = Url::fromRoute('commerce_order.address_book.overview', ['user' => $this->currentUser()->id()]);
    $form['address'] = ['#type' => 'link', '#title' => $this->t('Manage default shipping address'),
      '#url' => $address, '#access' => $address->access()];
    if ($pending && $enabled) {
      $form['pending_id'] = ['#type' => 'hidden', '#default_value' => (int) $pending['id']];
      $form['pending'] = ['#plain_text' => $this->t('After completing setup at Stripe, verify it here to activate your test card.')];
      $form['verify'] = ['#type' => 'submit', '#value' => $this->t('Verify completed Stripe setup')];
    }
    if ($active || $pending) {
      $form['withdraw'] = ['#type' => 'submit', '#value' => $this->t('Withdraw automatic payment consent')];
    }
    if ($enabled) {
      $options = $this->enrollment->billingOptions();
      if (!$options) {
        $form['needs_address'] = ['#plain_text' => $this->t('Save a default shipping address in your address book before setting up a test card.')];
        return $form;
      }
      $form['billing'] = [
        '#type' => 'select', '#title' => $this->t('Billing address for auction wins'),
        '#options' => $options, '#empty_option' => $this->t('Select a saved address'),
      ];
      $form['consent'] = ['#type' => 'checkbox', '#title' => BuyerEnrollment::TERMS];
      $form['start'] = ['#type' => 'submit', '#value' => $active
        ? $this->t('Replace test card at Stripe') : $this->t('Set up test card at Stripe')];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $action = $form_state->getTriggeringElement()['#parents'][0];
    try {
      if ($action === 'withdraw') {
        $this->enrollment->withdraw();
        if (!$this->currentUser()->hasPermission('place marketplace bids')) {
          $form_state->setRedirect('entity.user.canonical', ['user' => $this->currentUser()->id()]);
        }
        $this->messenger()->addStatus($this->t('Automatic payment consent withdrawn.'));
      }
      elseif ($action === 'check') {
        $this->enrollment->verifyBidder((int) $this->currentUser()->id());
        $this->messenger()->addStatus($this->t('Your saved card is still attached and has not expired.'));
      }
      elseif ($action === 'verify') {
        $this->enrollment->finish((int) $form_state->getValue('pending_id'));
        $this->messenger()->addStatus($this->t('Test card and consent verified.'));
      }
      elseif ($action === 'start') {
        $url = $this->enrollment->start((bool) $form_state->getValue('consent'), (int) $form_state->getValue('billing'));
        $form_state->setResponse(new TrustedRedirectResponse($url));
      }
    }
    catch (\DomainException $e) {
      $this->messenger()->addError($e->getMessage());
    }
    catch (\Exception $e) {
      $this->logger('marketplace_autopay')->error('Buyer card enrollment failed (@type).', ['@type' => get_class($e)]);
      $this->messenger()->addError($this->t('Card setup could not be verified. Please try again.'));
    }
  }

}
