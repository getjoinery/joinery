<?php
/**
 * PhoneNumberRequirement
 *
 * Tier 2 custom requirement: collects phone number using PhoneNumber model.
 *
 * @version 1.1 - the country code chosen is kept with the number; editing a cart line fills both in again
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));
require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));

class PhoneNumberRequirement extends AbstractProductRequirement {

    const LABEL = 'Phone Number';

    public function render_fields($formwriter, $product, $existing_data = []) {
        $given = null;
        if (!empty($existing_data['phn_phone_number'])) {
            $given = self::phone($existing_data);
        }
        PhoneNumber::renderFormFields($formwriter, [
            'required' => true,
            'include_user_id' => false,
            'model' => $given,
        ]);
    }

    /** The number on a form or a cart line, as a record that is not stored. */
    private static function phone(array $data): PhoneNumber {
        $phone = new PhoneNumber(NULL);
        $phone->set('phn_phone_number', (string)$data['phn_phone_number']);
        $phone->set('phn_cco_country_code_id', !empty($data['phn_cco_country_code_id']) ? (int)$data['phn_cco_country_code_id'] : null);
        return $phone;
    }

    /** The number as typed, after its country code: '+44 20 7946 0958'. One typed with a code of its own stands as it is. */
    public static function readable(array $data): string {
        $number = trim((string)$data['phn_phone_number']);
        if ($number === '' || $number[0] === '+' || empty($data['phn_cco_country_code_id'])) {
            return $number;
        }
        return trim(self::phone($data)->get_formatted_country_code() . ' ' . $number);
    }

    public function validate($post_data, $product) {
        $errors = [];
        if (empty($post_data['phn_phone_number']) || !is_string($post_data['phn_phone_number'])) {
            $errors[] = 'Phone Number is not valid';
        }
        return $errors;
    }

    public function process($post_data, $product, $order_detail, $user) {
        $data_array = [
            'phn_phone_number' => $post_data['phn_phone_number'],
            'phn_cco_country_code_id' => (int)($post_data['phn_cco_country_code_id'] ?? 0) ?: null,
        ];

        $display_array = [
            'Phone Number' => self::readable($data_array),
        ];

        return [$data_array, $display_array];
    }

    public function get_validation_info() {
        return [
            'phn_phone_number' => [
                'required' => ['true', 'Phone number is required'],
            ],
        ];
    }
}
