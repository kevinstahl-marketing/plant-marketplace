<?php

declare(strict_types=1);

namespace Drupal\marketplace_autopay\Form;

use Drupal\Core\Form\FormBase;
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
    $address = Url::fromRoute('commerce_order.address_book.overview', ['user' => $this->currentUser()->id()]);
    $form['address'] = ['#type' => 'link', '#title' => $this->t('Manage default shipping address'),
      '#url' => $address, '#access' => $address->access()];
    if ($pending && $enabled) {
      $form_state->set('pending', (int) $pending['id']);
      $form['verify'] = ['#type' => 'submit', '#value' => $this->t('Verify completed Stripe setup')];
    }
    if ($active || $pending) {
      $form['withdraw'] = ['#type' => 'submit', '#value' => $this->t('Withdraw automatic payment consent')];
    }
    if ($enabled) {
      $form['billing'] = [
        '#type' => 'select', '#title' => $this->t('Billing address for auction wins'),
        '#options' => $this->enrollment->billingOptions(), '#empty_option' => $this->t('Select a saved address'),
      ];
      $form['consent'] = ['#type' => 'checkbox', '#title' => BuyerEnrollment::TERMS];
      $form['start'] = ['#type' => 'submit', '#value' => $this->t('Set up test card at Stripe')];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $action = $form_state->getTriggeringElement()['#parents'][0];
    try {
      if ($action === 'withdraw') {
        $this->enrollment->withdraw();
        $this->messenger()->addStatus($this->t('Automatic payment consent withdrawn.'));
      }
      elseif ($action === 'verify') {
        $this->enrollment->finish((int) $form_state->get('pending'));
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
