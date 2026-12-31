<?php

declare(strict_types=1);

namespace Drupal\marketplace_auction\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\marketplace_auction\Entity\Auction;
use Drupal\marketplace_auction\Service\AuctionMediaManager;
use Drupal\marketplace_auction\ValueObject\ShippingSpecification;

/**
 * Shared auction listing fields and validation.
 */
trait AuctionListingFormTrait {

  protected function buildBiddingMode(
    array &$form,
    ?Auction $auction = NULL,
  ): void {

    $config = $this->config('marketplace_auction.settings');

    $defaultMode = $auction?->get('bidding_mode')->value
      ?? $config->get('default_bidding_mode')
      ?? Auction::MODE_PROXY;

    if ($config->get('allow_seller_bidding_mode') ?? TRUE) {
      $form['bidding_mode'] = [
        '#type' => 'radios',
        '#title' => $this->t('Bidding mode'),
        '#options' => [
          Auction::MODE_PROXY => $this->t('Automatic proxy bidding'),
          Auction::MODE_DIRECT => $this->t('Direct bidding'),
        ],
        '#default_value' => $defaultMode,
        '#required' => TRUE,
        '#description' => $this->t(
          'Proxy bidding allows buyers to enter a maximum amount. Direct bidding places the entered amount immediately.'
        ),
      ];
    }
    else {
      $form['bidding_mode'] = [
        '#type' => 'value',
        '#value' => $defaultMode,
      ];
    }

  }

  protected function buildShippingFields(
    array &$form,
    ?Auction $auction = NULL,
  ): void {

    $form['shipping'] = [
      '#type' => 'details',
      '#title' => $this->t('Shipping information'),
      '#description' => $this->t(
        'Enter the estimated weight and dimensions of the packed shipment.'
      ),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    if (\Drupal::moduleHandler()->moduleExists('marketplace_autopay')) {
      $cents = $auction?->get('flat_shipping_cents')->value;
      $form['shipping']['flat_rate'] = [
        '#type' => 'number', '#title' => $this->t('Flat shipping per auction (USD)'),
        '#description' => $this->t('Enter the full charge for one shipment. Enter 0 only if you offer free shipping.'),
        '#required' => TRUE, '#min' => '0', '#step' => '0.01',
        '#default_value' => $cents === NULL ? NULL : sprintf('%d.%02d', intdiv((int) $cents, 100), $cents % 100),
      ];
      $form['shipping']['destinations'] = [
        '#type' => 'select', '#title' => $this->t('Eligible shipping countries'),
        '#description' => $this->t('Choose the countries you can serve at this rate. Buyers also need an eligible store destination and a configured tax estimate.'),
        '#multiple' => TRUE, '#required' => TRUE,
        '#options' => \Drupal::service('country_manager')->getList(),
        '#default_value' => array_filter(explode(',', (string) $auction?->get('shipping_destinations')->value)),
      ];
      if (\Drupal::config('marketplace_autopay.settings')->get('require_bid_enrollment') || $auction?->get('excluded_us_regions')->value) {
        $form['shipping']['excluded_us_regions'] = [
          '#type' => 'select', '#title' => $this->t('US states or territories you do not ship to'),
          '#description' => $this->t('Optional seller restrictions. You are responsible for checking applicable shipping rules.'),
          '#multiple' => TRUE, '#options' => \Drupal::service('address.subdivision_repository')->getList(['US']),
          '#default_value' => array_filter(explode(',', (string) $auction?->get('excluded_us_regions')->value)),
        ];
      }
    }

    $measurements = [
      'pounds' => ['Pounds', 0, 110, 1],
      'ounces' => ['Ounces', 0, 15.99, 0.01],
      'length' => ['Package length (inches)', 0.1, 118, 0.1],
      'width' => ['Package width (inches)', 0.1, 118, 0.1],
      'height' => ['Package height (inches)', 0.1, 118, 0.1],
    ];

    foreach ($measurements as $key => [$label, $min, $max, $step]) {
      $form['shipping'][$key] = [
        '#type' => 'number',
        '#title' => $this->t($label),
        '#required' => TRUE,
        '#min' => $min,
        '#max' => $max,
        '#step' => $step,
      ];

      if (in_array($key, ['pounds', 'ounces'], TRUE)) {
        $form['shipping'][$key]['#default_value'] = 0;
      }
    }

    $form['shipping']['handling_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Handling time (business days)'),
      '#required' => TRUE,
      '#min' => 1,
      '#max' => 30,
      '#step' => 1,
      '#default_value' => 2,
    ];


    if ($auction) {
      $totalOunces =
        (int) $auction->get('package_weight_g')->value
        / 28.349523125;

      $pounds = (int) floor($totalOunces / 16);
      $ounces = round($totalOunces - $pounds * 16, 2);

      if ($ounces >= 16) {
        $pounds++;
        $ounces = 0;
      }

      $defaults = [
        'pounds' => $pounds,
        'ounces' => $ounces,
        'length' => round(
          (int) $auction->get('package_length_mm')->value / 25.4,
          1
        ),
        'width' => round(
          (int) $auction->get('package_width_mm')->value / 25.4,
          1
        ),
        'height' => round(
          (int) $auction->get('package_height_mm')->value / 25.4,
          1
        ),
        'handling_days' => (int) $auction->get('handling_days')->value,
      ];

      foreach ($defaults as $key => $value) {
        $form['shipping'][$key]['#default_value'] = $value;
      }

      $form['shipping']['#marketplace_original'] = [
        'defaults' => $defaults,
        'fields' => [
          'package_weight_g' => (int) $auction->get('package_weight_g')->value,
          'package_length_mm' => (int) $auction->get('package_length_mm')->value,
          'package_width_mm' => (int) $auction->get('package_width_mm')->value,
          'package_height_mm' => (int) $auction->get('package_height_mm')->value,
          'handling_days' => (int) $auction->get('handling_days')->value,
        ],
      ];
    }

  }

  protected function validateShipping(
    FormStateInterface $form_state,
  ): void {

    $shipping = $form_state->getValue('shipping', []);

    try {
      foreach ([
        'pounds', 'ounces', 'length',
        'width', 'height', 'handling_days',
      ] as $key) {
        if (!isset($shipping[$key]) || !is_numeric($shipping[$key])) {
          throw new \DomainException('Enter all package measurements.');
        }
      }

      if ((float) $shipping['handling_days'] !==
        (float) (int) $shipping['handling_days']) {
        throw new \DomainException('Handling time must be a whole number.');
      }

      if ((float) $shipping['pounds'] !==
        (float) (int) $shipping['pounds']) {
        throw new \DomainException('Enter whole pounds and remaining ounces.');
      }

      $specification = ShippingSpecification::fromImperial(
        (float) $shipping['pounds'],
        (float) $shipping['ounces'],
        (float) $shipping['length'],
        (float) $shipping['width'],
        (float) $shipping['height'],
        (int) $shipping['handling_days'],
      );

      $values = $specification->toFieldValues();

      $completeForm = $form_state->getCompleteForm();
      $original = $completeForm['shipping']['#marketplace_original'] ?? NULL;

      if ($original) {
        $groups = [
          'package_weight_g' => ['pounds', 'ounces'],
          'package_length_mm' => ['length'],
          'package_width_mm' => ['width'],
          'package_height_mm' => ['height'],
          'handling_days' => ['handling_days'],
        ];

        foreach ($groups as $field => $keys) {
          $unchanged = TRUE;

          foreach ($keys as $key) {
            if ((float) $shipping[$key] !==
                (float) $original['defaults'][$key]) {
              $unchanged = FALSE;
              break;
            }
          }

          if ($unchanged) {
            $values[$field] = $original['fields'][$field];
          }
        }
      }

      if (\Drupal::moduleHandler()->moduleExists('marketplace_autopay')) {
        if (!preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/D', (string) ($shipping['flat_rate'] ?? ''), $parts)) {
          throw new \DomainException('Enter a flat shipping charge in dollars and cents.');
        }
        $countries = array_values($shipping['destinations'] ?? []);
        if (!$countries || array_diff($countries, array_keys(\Drupal::service('country_manager')->getList()))) {
          throw new \DomainException('Choose eligible shipping countries.');
        }
        sort($countries);
        $values['flat_shipping_cents'] = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        $values['shipping_destinations'] = implode(',', $countries);
        $excluded = array_values($shipping['excluded_us_regions'] ?? []);
        if ($excluded && (!in_array('US', $countries, TRUE)
          || array_diff($excluded, array_keys(\Drupal::service('address.subdivision_repository')->getList(['US']))))) {
          throw new \DomainException('Choose the US as a destination before excluding individual states.');
        }
        sort($excluded);
        $values['excluded_us_regions'] = $excluded ? implode(',', $excluded) : NULL;
      }
      $form_state->set('validated_shipping', $values);
    }
    catch (\DomainException $exception) {
      $form_state->setErrorByName(
        'shipping',
        $exception->getMessage(),
      );
    }

  }

  protected function validateListingTerms(
    FormStateInterface $form_state,
  ): void {

    foreach (['starting_price', 'bid_increment'] as $field) {
      $value = (string) $form_state->getValue($field);

      if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', $value)) {
        $form_state->setErrorByName(
          $field,
          $this->t('Enter a valid monetary amount.')
        );
        continue;
      }

      $parts = explode('.', $value, 2);

      $cents = ((int) $parts[0] * 100)
        + (int) str_pad($parts[1] ?? '', 2, '0');

      if ($cents < 1 || $cents > 10000000) {
        $form_state->setErrorByName(
          $field,
          $this->t('Amount is outside the allowed range.')
        );
        continue;
      }

      $form_state->set($field . '_cents', $cents);
    }

    if (trim((string) $form_state->getValue('title')) === '') {
      $form_state->setErrorByName(
        'title',
        $this->t('Enter a listing title.')
      );
    }

    $description = trim(
      (string) $form_state->getValue('description')
    );

    if ($description === '' || mb_strlen($description) > 20000) {
      $form_state->setErrorByName(
        'description',
        $this->t('Enter a description of up to 20,000 characters.')
      );
    }
  }


  /**
   * Builds managed photograph upload fields.
   */
  protected function resolvePhotoAlt(
    string $alt,
    string $title,
    int $index,
  ): string {
    $alt = trim($alt);

    if ($alt !== '') {
      return $alt;
    }

    return mb_substr(
      trim($title) . ' - Photograph ' . ($index + 1),
      0,
      255
    );
  }

  protected function buildPhotoFields(array &$form): void {

    $form['photos'] = [
      '#type' => 'details',
      '#title' => $this->t('Listing photographs'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#description' => $this->t(
        'Upload up to eight photographs. The first photograph is your cover image.'
      ),
    ];

    for ($i = 0; $i < AuctionMediaManager::MAX_IMAGES; $i++) {
      $form['photos'][$i] = [
        '#type' => 'details',
        '#title' => $i === 0
          ? $this->t('Primary photograph')
          : $this->t('Photograph @number', [
            '@number' => $i + 1,
          ]),
        '#open' => $i === 0,
      ];

      $form['photos'][$i]['file'] = [
        '#type' => 'managed_file',
        '#title' => $this->t('Image'),
        '#upload_location' => AuctionMediaManager::UPLOAD_LOCATION,
        '#upload_validators' => AuctionMediaManager::getUploadValidators(),
        '#multiple' => FALSE,
        '#accept' => 'image/jpeg,image/png,image/webp',
      ];

      $form['photos'][$i]['alt'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Alternative text'),
        '#maxlength' => 255,
        '#description' => $this->t(
          'Optional. If left blank, alternative text is generated from the listing title.'
        ),
      ];
    }

  }

}
