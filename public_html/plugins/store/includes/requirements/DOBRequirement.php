<?php
/**
 * DOBRequirement
 *
 * Tier 2 custom requirement: collects date of birth using 3-dropdown UI.
 *
 * @version 1.1 - editing a cart line fills the date in again
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));

class DOBRequirement extends AbstractProductRequirement {

    const LABEL = 'Date of Birth';

    public function render_fields($formwriter, $product, $existing_data = []) {
        $options = function (string $field, array $choices) use ($existing_data): string {
            $given = is_scalar($existing_data[$field] ?? null) ? (int)$existing_data[$field] : 0;
            $out = '<option value=""' . ($given ? '' : ' selected') . '></option>';
            foreach ($choices as $value => $label) {
                $out .= '<option value="' . $value . '"' . ((int)$value === $given ? ' selected' : '') . '>' . $label . '</option>';
            }
            return $out;
        };
        $months = ['01' => '01 - January', '02' => '02 - February', '03' => '03 - March', '04' => '04 - April', '05' => '05 - May',
            '06' => '06 - June', '07' => '07 - July', '08' => '08 - August', '09' => '09 - September', '10' => '10 - October',
            '11' => '11 - November', '12' => '12 - December'];
        $days = range(1, 31);
        $years = range((int)date('Y'), 1900, -1);
?>
        <div id="dob_container" class="errorplacement sm:col-span-6">
            <label for="dob_date" class="block text-sm font-medium text-gray-700">Date of Birth</label>

            <select style="width: 175px" name="dob_month" id="dob_month" class="mt-1 text-base border-gray-300 focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm rounded-md">
            <?php echo $options('dob_month', $months); ?>
            </select>

            <select style="width: 75px;" class="mt-1  text-base border-gray-300 focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm rounded-md" name="dob_day" id="dob_day">
            <?php echo $options('dob_day', array_combine($days, $days)); ?>
            </select>

            <select style="width: 100px;" name="dob_year" id="dob_year" class="mt-1 text-base border-gray-300 focus:outline-none focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm rounded-md">
            <?php echo $options('dob_year', array_combine($years, $years)); ?>
            </select>
        </div>
<?php
    }

    public function validate($post_data, $product) {
        $errors = [];

        if (empty($post_data['dob_month']) || empty($post_data['dob_day']) || empty($post_data['dob_year'])) {
            $errors[] = 'Date of Birth must be fully filled out.';
            return $errors;
        }

        if (!is_numeric($post_data['dob_month']) || !is_numeric($post_data['dob_day']) || !is_numeric($post_data['dob_year'])) {
            $errors[] = 'Date of Birth is invalid.';
            return $errors;
        }

        $day = intval($post_data['dob_day']);
        $month = intval($post_data['dob_month']);
        $year = intval($post_data['dob_year']);

        if ($day < 1 || $day > 31 || $month < 1 || $month > 12 || $year < 1900 || $year > 2030) {
            $errors[] = 'Date of Birth is invalid.';
        }

        return $errors;
    }

    public function process($post_data, $product, $order_detail, $user) {
        $day = intval($post_data['dob_day']);
        $month = intval($post_data['dob_month']);
        $year = intval($post_data['dob_year']);

        $data_array = [
            'dob_day' => $day,
            'dob_month' => $month,
            'dob_year' => $year,
        ];

        $display_array = [
            'Date Of Birth' => $month . '/' . $day . '/' . $year,
        ];

        return [$data_array, $display_array];
    }

    public function get_validation_info() {
        return [
            'dob_month' => [
                'required' => ['true', 'Please enter the month you were born', 'dob_container'],
            ],
            'dob_day' => [
                'required' => ['true', 'Please enter the day of the month you were born', 'dob_container'],
            ],
            'dob_year' => [
                'required' => ['true', 'Please enter the year you were born', 'dob_container'],
            ],
        ];
    }
}
