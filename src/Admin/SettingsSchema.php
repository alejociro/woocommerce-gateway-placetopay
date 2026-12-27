<?php

namespace PlacetoPay\PaymentMethod\Admin;

use PlacetoPay\PaymentMethod\GatewayMethod;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * The settings of the gateway for the admin page, grouped in sections.
 *
 * The fields are still the WooCommerce settings fields of the gateway (`CountryConfig::getFields()`), so each
 * white label shows only its own fields and the values stay in the same option (`woocommerce_{id}_settings`).
 */
class SettingsSchema
{
    /**
     * Section of each field. A field of a white label that is not listed here goes to the "other" section.
     */
    const SECTIONS = [
        'connection' => ['enviroment_mode', 'custom_connection_url', 'login', 'tran_key'],
        'checkout' => [
            'fill_buyer_information',
            'allow_partial_payments',
            'allow_to_pay_with_pending_orders',
            'use_lightbox',
            'skip_result',
            'redirect_page_id',
            'expiration_time_minutes',
            'payment_button_image',
        ],
        'amounts' => ['minimum_amount', 'maximum_amount', 'taxes_others', 'taxes_ico', 'taxes_ice', 'discount', 'invoice'],
        'saved_cards' => ['saved_cards'],
    ];

    /**
     * Shown in the header of the page.
     */
    const HEADER_FIELDS = ['enabled'];

    /**
     * Read only information of the integration, shown with a copy button instead of as a field.
     */
    const INFORMATION_FIELDS = ['endpoint', 'schedule_task_path'];

    /**
     * Never sent to the browser. An empty value when saving keeps the saved one.
     */
    const SECRET_FIELDS = ['tran_key'];

    /**
     * @var GatewayMethod
     */
    private $gateway;

    public function __construct(GatewayMethod $gateway)
    {
        $this->gateway = $gateway;

        // The gateway builds its fields when the plugin loads, before the translations are loaded.
        $this->gateway->initFormFields();
    }

    public function toArray(): array
    {
        $fields = $this->fields();
        $sections = [];

        foreach (array_keys(self::SECTIONS) as $section) {
            $sections[$section] = [];
        }

        $sections['other'] = [];

        foreach ($fields as $key => $field) {
            if (in_array($key, self::HEADER_FIELDS, true)) {
                continue;
            }

            $sections[$this->sectionOf($key)][] = $field;
        }

        foreach (self::SECTIONS as $section => $keys) {
            usort($sections[$section], function ($a, $b) use ($keys) {
                return array_search($a['key'], $keys, true) <=> array_search($b['key'], $keys, true);
            });
        }

        return [
            'sections' => array_filter($sections),
            'header' => array_values(array_intersect_key($fields, array_flip(self::HEADER_FIELDS))),
            'values' => $this->values(),
            'secrets' => $this->savedSecrets(),
        ];
    }

    /**
     * Saves the values with the WooCommerce settings API of the gateway, so they are validated and stored as
     * when they are saved in the WooCommerce payments settings.
     *
     * @return string[] Errors of the validation.
     */
    public function save(array $values): array
    {
        $this->gateway->init_settings();
        $postData = [];

        foreach ($this->gateway->get_form_fields() as $key => $field) {
            $type = $this->gateway->get_field_type($field);
            $value = array_key_exists($key, $values) && $this->isEditable($key)
                ? $values[$key]
                : $this->gateway->get_option($key);

            if (in_array($key, self::SECRET_FIELDS, true) && ($value === '' || $value === null)) {
                $value = $this->gateway->get_option($key);
            }

            if ($type === 'checkbox') {
                if ($value === true || $value === 'yes') {
                    $postData[$this->gateway->get_field_key($key)] = '1';
                }

                continue;
            }

            if ($type === 'multiselect') {
                $value = $this->selected($value);

                // Without the key WooCommerce saves an empty multiselect as '', as its settings page does.
                if ($value !== []) {
                    $postData[$this->gateway->get_field_key($key)] = $value;
                }

                continue;
            }

            $postData[$this->gateway->get_field_key($key)] = (string) $value;
        }

        $this->gateway->set_post_data($postData);
        $this->gateway->process_admin_options();
        $this->gateway->set_post_data([]);

        return $this->gateway->get_errors();
    }

    public function values(): array
    {
        $values = [];

        foreach ($this->gateway->get_form_fields() as $key => $field) {
            if (in_array($key, self::SECRET_FIELDS, true) || in_array($key, self::INFORMATION_FIELDS, true)) {
                continue;
            }

            $value = $this->gateway->get_option($key);

            if ($this->gateway->get_field_type($field) === 'checkbox') {
                $value = $value === 'yes';
            } elseif ($this->gateway->get_field_type($field) === 'multiselect') {
                $value = $this->selected($value);
            } else {
                $value = (string) $value;
            }

            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private function selected($value): array
    {
        return array_values(array_filter(array_map('strval', (array) $value), function ($item) {
            return $item !== '';
        }));
    }

    private function fields(): array
    {
        $fields = [];

        foreach ($this->gateway->get_form_fields() as $key => $field) {
            if (in_array($key, self::INFORMATION_FIELDS, true)) {
                continue;
            }

            $type = $this->gateway->get_field_type($field);

            $fields[$key] = [
                'key' => $key,
                'type' => $type,
                'title' => $this->text($field['title'] ?? ''),
                'label' => $this->text($field['label'] ?? ''),
                'description' => $this->text($field['description'] ?? ''),
                'options' => $this->options($field['options'] ?? []),
                'readOnly' => !empty($field['custom_attributes']['readonly']),
                'secret' => in_array($key, self::SECRET_FIELDS, true),
            ];
        }

        return $fields;
    }

    private function savedSecrets(): array
    {
        $saved = [];

        foreach (self::SECRET_FIELDS as $key) {
            $saved[$key] = $this->gateway->get_option($key) !== '';
        }

        return $saved;
    }

    private function isEditable(string $key): bool
    {
        return !in_array($key, self::INFORMATION_FIELDS, true);
    }

    private function sectionOf(string $key): string
    {
        foreach (self::SECTIONS as $section => $keys) {
            if (in_array($key, $keys, true)) {
                return $section;
            }
        }

        return 'other';
    }

    private function options(array $options): array
    {
        $list = [];

        foreach ($options as $value => $label) {
            $list[] = ['value' => (string) $value, 'label' => $this->text((string) $label)];
        }

        return $list;
    }

    /**
     * Some descriptions of the fields have HTML for the WooCommerce settings page, the admin page shows text.
     */
    private function text(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace(['<br />', '<br/>', '<br>'], ' ', $text))));
    }
}
