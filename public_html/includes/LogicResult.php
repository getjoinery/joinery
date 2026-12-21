<?php
/**
 * Standard result object for logic functions
 * Provides consistent return format and redirect handling
 *
 * @version 1.1 - not_found(): the site's 404 page, or a 404 from the API
 */
class LogicResult {
    public $redirect = null;
    public $data = [];
    public $error = null;
    public $validation_errors = [];

    /**
     * Factory method for creating a redirect result
     * @param string $url The URL to redirect to
     * @param array $data Optional data to pass (not used in redirects typically)
     * @return LogicResult
     */
    public static function redirect($url, $data = []) {
        $result = new self();
        $result->redirect = $url;
        $result->data = $data;
        return $result;
    }

    /**
     * Factory method for creating a render result with data for the view
     * @param array $data Data to pass to the view
     * @return LogicResult
     */
    public static function render($data = []) {
        $result = new self();
        $result->data = $data;
        return $result;
    }

    /**
     * Factory method for creating an error result
     * @param string $message The error message
     * @param array $data Optional data to pass along with error
     * @return LogicResult
     */
    public static function error($message, $data = []) {
        $result = new self();
        $result->error = $message;
        $result->data = $data;
        return $result;
    }

    /**
     * Nothing is at this address: a page shows the site's 404 page, an API
     * call answers 404 (data.http_status, as any refusal may name its status).
     * @param string $message What the API caller is told
     * @return LogicResult
     */
    public static function not_found($message = 'Not found.') {
        return self::error($message, array('http_status' => 404));
    }

    public function isNotFound() {
        return $this->error && is_array($this->data) && (int)($this->data['http_status'] ?? 0) === 404;
    }

    public function hasValidationErrors() {
        return !empty($this->validation_errors);
    }

    public function addValidationError($field, $message) {
        $this->validation_errors[$field] = $message;
        if (!$this->error) {
            $this->error = 'Please correct the errors below';
        }
    }
}