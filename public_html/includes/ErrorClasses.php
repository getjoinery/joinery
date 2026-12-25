<?php
require_once(__DIR__ . '/ErrorHandler.php');

/**
 * Error Classes - Exceptions and Handlers
 * 
 * All exceptions and error handlers consolidated into one file for maximum minimalism.
 * Contains: All exception classes + WebErrorHandler, AdminErrorHandler, AjaxErrorHandler, ApiErrorHandler, CliErrorHandler
 */

// ================================
// HTTP STATUS
// ================================

/**
 * The HTTP status of an uncaught exception: one rule for the web, admin, ajax
 * and API handlers. A request the server refused answers 4xx; only a fault
 * answers 500, so uptime checks, logs and clients can tell the two apart.
 */
final class ErrorStatus {

    public static function of(\Throwable $exception): int {
        if ($exception instanceof \LogicRefusal) {
            return 422;   // the status /api/v1 gives the same LogicResult::error
        }
        if ($exception instanceof ValidationException) {
            return 400;
        }
        if ($exception instanceof AuthenticationException) {
            return 401;
        }
        // A page refused to a visitor whose level is too low says 401, the
        // code its thrower gives it (SessionControl::check_permission()).
        if ($exception instanceof \SystemAuthenticationError && $exception->getCode() === 401) {
            return 401;
        }
        if ($exception instanceof AuthorizationException || $exception instanceof \SystemAuthenticationError) {
            return 403;
        }
        // Marked as an error the user can fix: their request, not a fault.
        if ($exception instanceof \DisplayableErrorMessage || $exception instanceof \DisplayableErrorMessageNoLog) {
            return 400;
        }
        // A record asked for with no key: a page opened without the row it
        // shows (an edit link without its id). Nothing there to show, not a
        // server fault; it is still recorded, so a code path that loads with
        // no key is seen.
        if ($exception instanceof \SystemBaseNoKeyError) {
            return 404;
        }
        return 500;
    }

    /**
     * What the caller of a record or a ceremony may be told: the thrower's own
     * words when they were written for a person (a model's refusal, any
     * Displayable error, a displayable BaseException), one fixed sentence when
     * the database refused a value, and null for a fault, which the caller
     * throws on so that it is recorded and answered with a reference. The
     * database's own text never leaves: it quotes the stored row.
     */
    public static function callerMessage(\Throwable $exception): ?string {
        if (in_array(substr(self::sqlState($exception), 0, 2), ['22', '23'], true)) {
            return self::VALUE_REFUSED;
        }
        if (self::sqlState($exception) !== '') {
            return null;
        }
        if ($exception instanceof \SystemBaseException
                || $exception instanceof \DisplayableErrorMessage
                || $exception instanceof \DisplayableErrorMessageNoLog
                || $exception instanceof \DisplayablePermanentErrorMessage
                || $exception instanceof \DisplayablePermanentErrorMessageNoLog
                || ($exception instanceof BaseException && $exception->shouldDisplay())) {
            return $exception->getMessage();
        }
        return null;
    }

    /** Class 22 is a value the database could not read, class 23 one a rule of the table refused. */
    const VALUE_REFUSED = 'the database refused a value: one that is required is missing, one is of the wrong kind or too long, or another record has it already';

    /**
     * The five-character SQLSTATE behind an exception, or ''. Read from the
     * driver's own error, the innermost one: a wrapper keeps the code as a
     * number, which turns 22P02 into 22.
     */
    public static function sqlState(\Throwable $exception): string {
        $state = '';
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException) {
                $state = (string)($e->errorInfo[0] ?? $e->getCode());
            }
        }
        return $state;
    }

    /**
     * An exception's raw text for a site that shows errors (show_errors), with
     * what a database error quotes and every credential masked.
     */
    public static function shownText(\Throwable $exception): string {
        return LogRedactor::errorMessage($exception->getMessage());
    }

    /**
     * Whether it is expected, so it is not recorded as an error and offers
     * nothing to report: what its thrower marked (the NoLog family), and a
     * request refused for who is asking (sign in, level, row rule). A refusal
     * a signed-in person meets is recorded as access_refused by Access, and
     * a refused model write logs its own [WRITE_REFUSED] line naming the code
     * that wrote, so neither needs an error row as well.
     */
    public static function isExpected(\Throwable $exception): bool {
        return $exception instanceof \DisplayableErrorMessageNoLog
            || $exception instanceof \DisplayablePermanentErrorMessageNoLog
            || $exception instanceof \SystemAuthenticationError
            || $exception instanceof AuthenticationException
            || $exception instanceof AuthorizationException;
    }
}

// ================================
// BASE EXCEPTION
// ================================

abstract class BaseException extends Exception {
    protected string $userMessage = 'An error occurred.';
    protected array $context = [];
    protected bool $shouldLog = true;
    protected bool $shouldDisplay = true;
    
    public function __construct(
        string $message = "An error occurred", 
        int $code = 0, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous);
        $this->context = $context;
    }
    
    public function getUserMessage(): string {
        return $this->userMessage;
    }
    
    public function getContext(): array {
        return $this->context;
    }
    
    public function setContext(array $context): void {
        $this->context = array_merge($this->context, $context);
    }

    /**
     * The context with its values left out: what a log line or a report
     * printed off a terminal may carry. A list (a query's bound values)
     * becomes the names it was bound under; anything else becomes the word
     * for its type. A bound value is whatever the query was about, a
     * member's address or a password hash as readily as an id. The keys are
     * sent, cleaned: a context must be keyed by names, never by data.
     */
    public function getContextNames(): array {
        return self::namesOf($this->context);
    }

    /** What getContextNames() makes of any array: a session, a request's fields. */
    public static function namesOf(array $values): array {
        $clean = function ($name) {
            return substr(preg_replace('/[^A-Za-z0-9_:.\-]/', '', (string)$name), 0, 64);
        };
        $names = [];
        foreach (array_slice($values, 0, 50, true) as $key => $value) {
            $names[$clean($key)] = is_array($value)
                ? array_map($clean, array_slice(array_keys($value), 0, 50))
                : gettype($value);
        }
        return $names;
    }
    
    public function shouldLog(): bool {
        return $this->shouldLog;
    }
    
    public function shouldDisplay(): bool {
        return $this->shouldDisplay;
    }
}

// ================================
// VALIDATION EXCEPTIONS
// ================================

class ValidationException extends BaseException {
    protected string $userMessage = 'Please check your input and try again.';
    protected array $fieldErrors = [];
    
    public function __construct(
        string $message = "Validation failed", 
        array $fieldErrors = [],
        int $code = 400, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->fieldErrors = $fieldErrors;
    }
    
    public function getFieldErrors(): array {
        return $this->fieldErrors;
    }
    
    public function hasFieldErrors(): bool {
        return !empty($this->fieldErrors);
    }
}

// ================================
// AUTHENTICATION EXCEPTIONS
// ================================

class AuthenticationException extends BaseException {
    protected string $userMessage = 'Authentication failed. Please log in again.';
    
    public function __construct(
        string $message = "Authentication failed", 
        int $code = 401, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
    }
}

// ================================
// AUTHORIZATION EXCEPTIONS  
// ================================

class AuthorizationException extends BaseException {
    protected string $userMessage = 'You do not have permission to perform this action.';
    protected int $requiredPermissionLevel = 0;
    
    public function __construct(
        string $message = "Access denied", 
        int $requiredPermissionLevel = 0,
        int $code = 403, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->requiredPermissionLevel = $requiredPermissionLevel;
    }
    
    public function getRequiredPermissionLevel(): int {
        return $this->requiredPermissionLevel;
    }
}

// ================================
// BUSINESS LOGIC EXCEPTIONS
// ================================

class BusinessLogicException extends BaseException {
    protected string $userMessage = 'This action cannot be completed at this time.';
    protected string $businessRule = '';
    
    public function __construct(
        string $message = "Business logic violation", 
        int $code = 422, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
    }
    
    public function setBusinessRule(string $rule): void {
        $this->businessRule = $rule;
    }
    
    public function getBusinessRule(): string {
        return $this->businessRule;
    }
}

// ================================
// EXTERNAL SERVICE EXCEPTIONS
// ================================

class ExternalServiceException extends BaseException {
    protected string $userMessage = 'A service is temporarily unavailable. Please try again later.';
    protected string $serviceName = '';
    protected array $serviceContext = [];
    
    public function __construct(
        string $message = "External service error", 
        string $serviceName = '',
        array $serviceContext = [],
        int $code = 503, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->serviceName = $serviceName;
        $this->serviceContext = $serviceContext;
    }
    
    public function getServiceName(): string {
        return $this->serviceName;
    }
    
    public function getServiceContext(): array {
        return $this->serviceContext;
    }
}

// ================================
// DATABASE EXCEPTIONS
// ================================

class DatabaseException extends BaseException {
    protected string $userMessage = 'A database error occurred. Please try again.';
    protected bool $shouldDisplay = false; // Don't show DB errors to users
    protected string $query = '';
    protected array $bindings = [];
    
    public function __construct(
        string $message = "Database error", 
        int $code = 500, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
    }
    
    public function setQuery(string $query): void {
        $this->query = $query;
    }
    
    public function getQuery(): string {
        return $this->query;
    }
    
    public function setBindings(array $bindings): void {
        $this->bindings = $bindings;
    }
    
    public function getBindings(): array {
        return $this->bindings;
    }
}

// ================================
// FILE SYSTEM EXCEPTIONS
// ================================

class FileSystemException extends BaseException {
    protected string $userMessage = 'A file operation error occurred.';
    protected string $filePath = '';
    protected string $operation = '';
    
    public function __construct(
        string $message = "File operation failed", 
        string $filePath = '',
        string $operation = '',
        int $code = 0, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->filePath = $filePath;
        $this->operation = $operation;
    }
    
    public function getFilePath(): string {
        return $this->filePath;
    }
    
    public function getOperation(): string {
        return $this->operation;
    }
}

// ================================
// SYSTEM EXCEPTIONS
// ================================

class SystemException extends BaseException {
    protected string $userMessage = 'A system error occurred.';
    protected string $component = '';
    
    public function __construct(
        string $message = "System error", 
        string $component = '',
        int $code = 500, 
        ?\Throwable $previous = null,
        array $context = []
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->component = $component;
    }
    
    public function getComponent(): string {
        return $this->component;
    }
}

// ================================
// ERROR HANDLER CLASSES
// ================================

class WebErrorHandler implements ErrorHandlerInterface {
    
    public function handle(\Throwable $exception, ErrorContext $context): ErrorResponse {
        $html = $this->renderErrorPage($exception, $context);
        return new HtmlResponse($html, $this->getStatusCode($exception));
    }
    
    public function supports(ErrorContext $context): bool {
        return !$context->isAjax() && !$context->isCli();
    }
    
    private function renderErrorPage(\Throwable $exception, ErrorContext $context): string {
        $title = $this->getErrorTitle($exception);
        $message = $this->getErrorMessage($exception);
        $showDebug = $this->shouldShowDebug($exception);
        
        $html = '<!DOCTYPE html><html><head>';
        $html .= '<title>' . htmlspecialchars($title) . '</title>';
        $html .= '<meta charset="utf-8">';
        $html .= '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $html .= $this->getErrorStyles();
        $html .= '</head><body>';
        
        $html .= '<div class="error-container">';
        $html .= '<h1>' . htmlspecialchars($title) . '</h1>';
        $html .= '<p class="error-message">' . htmlspecialchars($message) . '</p>';
        
        if ($showDebug) {
            $html .= $this->renderDebugInfo($exception);
        }
        
        $html .= $this->renderActions($exception, $context);
        $html .= '</div>';
        
        // Guarded: an error page must still render when the error was the
        // class loader's.
        $html .= class_exists('PageScript') ? PageScript::src('assets/js/error-page.js') : '';
        $html .= '</body></html>';
        
        return $html;
    }
    
    private function getErrorTitle(\Throwable $exception): string {
        if ($exception instanceof ValidationException) {
            return 'Input Error';
        }
        
        if ($exception instanceof AuthenticationException) {
            return 'Authentication Required';
        }
        
        if ($exception instanceof AuthorizationException) {
            return 'Access Denied';
        }
        
        return 'An Error Occurred';
    }
    
    private function getErrorMessage(\Throwable $exception): string {
        if ($exception instanceof BaseException && $exception->shouldDisplay()) {
            return $exception->getUserMessage();
        }

        // The SystemBase exception family marks user-safe messages with these
        // interfaces — that marking is the whole point of throwing them, so
        // honor it here too (message only; title/status stay generic).
        if ($exception instanceof \DisplayableErrorMessage
                || $exception instanceof \DisplayableErrorMessageNoLog
                || $exception instanceof \DisplayablePermanentErrorMessage
                || $exception instanceof \DisplayablePermanentErrorMessageNoLog) {
            return $exception->getMessage();
        }

        if ($this->isProduction()) {
            return 'We apologize for the inconvenience.';
        }

        return $exception->getMessage();
    }
    
    private function getStatusCode(\Throwable $exception): int {
        return ErrorStatus::of($exception);
    }
    
    private function shouldShowDebug(\Throwable $exception): bool {
        return !$this->isProduction();
    }
    
    private function renderDebugInfo(\Throwable $exception): string {
        $html = '<div class="debug-info">';
        $html .= '<h3>Debug Information</h3>';
        $html .= '<p><strong>Exception:</strong> ' . htmlspecialchars(get_class($exception)) . '</p>';
        $html .= '<p><strong>Message:</strong> ' . htmlspecialchars(ErrorStatus::shownText($exception)) . '</p>';
        $html .= '<p><strong>File:</strong> ' . htmlspecialchars($exception->getFile()) . '</p>';
        $html .= '<p><strong>Line:</strong> ' . htmlspecialchars($exception->getLine()) . '</p>';
        
        if ($exception instanceof BaseException) {
            $context = $exception->getContext();
            if (!empty($context)) {
                $html .= '<p><strong>Context:</strong></p>';
                $html .= '<pre>' . htmlspecialchars(print_r($context, true)) . '</pre>';
            }
        }
        
        $html .= '<details><summary>Stack Trace</summary>';
        $html .= '<pre>' . htmlspecialchars($exception->getTraceAsString()) . '</pre>';
        $html .= '</details>';
        $html .= '</div>';
        
        return $html;
    }
    
    /**
     * "Go Back". assets/js/error-page.js makes it the browser's own Back, so a
     * form the visitor was filling in keeps what they typed. Without the
     * script it is a link to the page they came from on this site, or to the
     * home page when there is none: no inline handler either way
     * (specs/strict_script_policy.md).
     */
    protected static function backLink(): string {
        $to = self::sameSiteReferer();
        return '<a href="' . htmlspecialchars($to !== '' ? $to : '/', ENT_QUOTES) . '" class="btn btn-secondary" data-jy-history-back>Go Back</a>';
    }

    /** The referring page's path and query when it was on this site, else ''. */
    protected static function sameSiteReferer(): string {
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $parts = $ref !== '' ? parse_url($ref) : false;
        if (!is_array($parts) || $host === '' || strcasecmp((string)($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''), $host) !== 0) {
            return '';
        }
        $to = (string)($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        return \SessionControl::is_local_path($to) ? $to : '';
    }

    protected function renderActions(\Throwable $exception, ErrorContext $context): string {
        $html = '<div class="error-actions">';
        
        if ($exception instanceof AuthenticationException) {
            $html .= '<a href="/login" class="btn btn-primary">Login</a>';
        } else {
            $html .= self::backLink();
            $html .= '<a href="/" class="btn btn-primary">Home</a>';
        }

        if (!ErrorStatus::isExpected($exception)) {
            $html .= $this->renderReportAction($context);
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * The "Report this problem" button, for a signed-in member only: guests
     * cannot send a report. It links to the report page with this error's
     * reference, so the report names the exact row.
     */
    protected function renderReportAction(ErrorContext $context): string {
        if (!$context->getUserId()) {
            return '';
        }
        $url = ErrorReference::reportUrl($context->getErrorId(), $context->getRequestUri());
        $html = '<p class="contact-info">You can report this to the people who maintain this software.</p>';
        $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" class="btn btn-secondary">Report this problem</a>';
        if ($context->getErrorId()) {
            $html .= '<p class="contact-info">Error reference: ' . intval($context->getErrorId()) . '</p>';
        }
        return $html;
    }
    
    protected function getErrorStyles(): string {
        return '<style>
            .error-container {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                color: #333;
                line-height: 1.6;
                max-width: 600px;
                margin: 50px auto;
                background: white;
                padding: 40px;
                border-radius: 8px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            }
            .error-container h1 {
                color: #d32f2f;
                margin-bottom: 20px;
                font-size: 28px;
                font-weight: 600;
            }
            .error-container .error-message {
                font-size: 16px;
                margin-bottom: 30px;
                color: #666;
            }
            .error-container .debug-info {
                background: #f8f9fa;
                padding: 20px;
                border-radius: 4px;
                margin: 20px 0;
                border-left: 4px solid #007bff;
            }
            .error-container .debug-info h3 {
                margin-top: 0;
                color: #007bff;
            }
            .error-container .debug-info pre {
                background: #e9ecef;
                padding: 10px;
                border-radius: 4px;
                overflow-x: auto;
                font-size: 12px;
            }
            .error-container .error-actions {
                margin-top: 30px;
                text-align: center;
            }
            .error-container .btn {
                display: inline-block;
                padding: 10px 20px;
                margin: 0 10px 10px 0;
                border: none;
                border-radius: 4px;
                text-decoration: none;
                font-size: 14px;
                font-weight: 500;
                cursor: pointer;
                transition: background-color 0.2s;
            }
            .error-container .btn-primary {
                background: #007bff;
                color: white;
            }
            .error-container .btn-primary:hover {
                background: #0056b3;
            }
            .error-container .btn-secondary {
                background: #6c757d;
                color: white;
            }
            .error-container .btn-secondary:hover {
                background: #545b62;
            }
            .error-container .contact-info {
                margin-top: 20px;
                font-size: 14px; 
                color: #666;
            }
            .error-container details {
                margin: 10px 0;
            }
            .error-container summary {
                cursor: pointer;
                font-weight: 500;
                color: #007bff;
            }
        </style>';
    }

    protected function isProduction(): bool {
        try {
            $settings = Globalvars::get_instance();
            return !$settings->get_setting('show_errors');
        } catch (\Throwable $e) {
            return true;
        }
    }
}

class AdminErrorHandler extends WebErrorHandler {
    
    public function supports(ErrorContext $context): bool {
        return $context->isAdmin() && !$context->isAjax() && !$context->isCli();
    }
    
    protected function getErrorStyles(): string {
        // Use Bootstrap classes for admin interface consistency
        // Styles scoped to .error-container to avoid overriding page styles on mid-render errors
        return '<style>
            .error-container {
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                color: #333;
                line-height: 1.6;
                max-width: 800px;
                margin: 20px auto;
                background: white;
                padding: 30px;
                border-radius: 0.375rem;
                box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
                border: 1px solid #dee2e6;
            }
            .error-container h1 {
                color: #dc3545;
                margin-bottom: 1rem;
                font-size: 2rem;
                font-weight: 500;
            }
            .error-container .error-message {
                font-size: 1.1rem;
                margin-bottom: 1.5rem;
                color: #6c757d;
            }
            .error-container .debug-info {
                background: #f8f9fa;
                padding: 1rem;
                border-radius: 0.375rem;
                margin: 1rem 0;
                border: 1px solid #e9ecef;
            }
            .error-container .debug-info h3 {
                margin-top: 0;
                color: #495057;
                font-size: 1.25rem;
            }
            .error-container .debug-info pre {
                background: #e9ecef;
                padding: 0.75rem;
                border-radius: 0.375rem;
                overflow-x: auto;
                font-size: 0.875rem;
                margin: 0.5rem 0;
            }
            .error-container .error-actions {
                margin-top: 2rem;
                text-align: left;
            }
            .error-container .btn {
                display: inline-block;
                padding: 0.5rem 1rem;
                margin: 0 0.5rem 0.5rem 0;
                border: 1px solid transparent;
                border-radius: 0.375rem;
                text-decoration: none;
                font-size: 0.875rem;
                font-weight: 400;
                cursor: pointer;
                transition: all 0.15s ease-in-out;
            }
            .error-container .btn-primary {
                background: #0d6efd;
                color: white;
                border-color: #0d6efd;
            }
            .error-container .btn-primary:hover {
                background: #0b5ed7;
                border-color: #0a58ca;
            }
            .error-container .btn-secondary {
                background: #6c757d;
                color: white;
                border-color: #6c757d;
            }
            .error-container .btn-secondary:hover {
                background: #5c636a;
                border-color: #565e64;
            }
            .error-container .contact-info {
                margin-top: 1rem;
                font-size: 0.875rem;
                color: #6c757d;
            }
            .error-container details {
                margin: 0.5rem 0;
            }
            .error-container summary {
                cursor: pointer;
                font-weight: 500;
                color: #0d6efd;
                padding: 0.25rem 0;
            }
            .error-container .alert {
                padding: 0.75rem 1.25rem;
                margin-bottom: 1rem;
                border: 1px solid transparent;
                border-radius: 0.375rem;
            }
            .error-container .alert-danger {
                color: #721c24;
                background-color: #f8d7da;
                border-color: #f5c6cb;
            }
        </style>';
    }
    
    protected function renderActions(\Throwable $exception, ErrorContext $context): string {
        $html = '<div class="error-actions">';
        
        if ($exception instanceof AuthenticationException) {
            $html .= '<a href="/login" class="btn btn-primary">Login to Admin</a>';
        } else {
            $html .= self::backLink();
            $html .= '<a href="/admin" class="btn btn-primary">Admin Dashboard</a>';
        }

        if (!ErrorStatus::isExpected($exception)) {
            $html .= $this->renderReportAction($context);
        }
        $html .= '</div>';
        
        return $html;
    }
}

class AjaxErrorHandler implements ErrorHandlerInterface {
    
    public function handle(\Throwable $exception, ErrorContext $context): ErrorResponse {
        $responseData = [
            'success' => false,
            'error' => $this->formatError($exception, $context)
        ];
        $ref = ErrorReference::forEnvelope();
        if ($ref !== null) {
            $responseData['error_ref'] = $ref;
        }
        
        if ($this->shouldIncludeDebugInfo($exception)) {
            $responseData['debug'] = [
                'type' => get_class($exception),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'code' => $exception->getCode()
            ];
        }
        
        return new JsonResponse($responseData, $this->getStatusCode($exception));
    }
    
    public function supports(ErrorContext $context): bool {
        return $context->isAjax();
    }
    
    private function formatError(\Throwable $exception, ErrorContext $context): array {
        if ($exception instanceof ValidationException) {
            return [
                'message' => $exception->getUserMessage(),
                'type' => 'validation',
                'fields' => $exception->getFieldErrors()
            ];
        }
        
        if ($exception instanceof AuthenticationException) {
            return [
                'message' => $exception->getUserMessage(),
                'type' => 'authentication',
                'redirect' => '/login'
            ];
        }
        
        if ($exception instanceof AuthorizationException) {
            return [
                'message' => $exception->getUserMessage(),
                'type' => 'authorization'
            ];
        }
        
        // The SystemBase exception family marks user-safe messages with these
        // interfaces — honor them here as the web handler does.
        if ($exception instanceof \DisplayableErrorMessage
                || $exception instanceof \DisplayableErrorMessageNoLog
                || $exception instanceof \DisplayablePermanentErrorMessage
                || $exception instanceof \DisplayablePermanentErrorMessageNoLog) {
            return [
                'message' => $exception->getMessage(),
                'type' => 'error'
            ];
        }

        return [
            'message' => $this->isProduction() ? 'An error occurred processing your request.' : ErrorStatus::shownText($exception),
            'type' => 'error'
        ];
    }
    
    private function getStatusCode(\Throwable $exception): int {
        return ErrorStatus::of($exception);
    }
    
    private function shouldIncludeDebugInfo(\Throwable $exception): bool {
        return !$this->isProduction() && !($exception instanceof BaseException && !$exception->shouldDisplay());
    }
    
    private function isProduction(): bool {
        try {
            $settings = Globalvars::get_instance();
            return !$settings->get_setting('show_errors');
        } catch (\Throwable $e) {
            return true; // Default to production mode if we can't determine
        }
    }
}

/**
 * An /api/ request speaks the /api/v1 envelope even when the failure is an
 * uncaught exception: {api_version, errortype, error: <string>, data} — the
 * exact shape api_error() sends, so a consumer parses one format however the
 * request died. Falling through to the Ajax handler put an OBJECT in `error`
 * ({message, type}, the legacy /ajax/ shape), which API clients render as
 * "[object Object]".
 */
class ApiErrorHandler implements ErrorHandlerInterface {

	public function handle(\Throwable $exception, ErrorContext $context): ErrorResponse {
		$envelope = [
			'api_version' => '1.0',
			'errortype' => $this->errorType($exception),
			'error' => $this->userMessage($exception),
			'data' => new \stdClass(),
		];
		$ref = ErrorReference::forEnvelope();
		if ($ref !== null) {
			$envelope['error_ref'] = $ref;
		}
		return new JsonResponse($envelope, $this->statusCode($exception));
	}

	public function supports(ErrorContext $context): bool {
		return strpos($context->getRequestUri(), '/api/') === 0;
	}

	private function errorType(\Throwable $exception): string {
		if ($exception instanceof ValidationException) {
			return 'ValidationError';
		}
		if ($exception instanceof AuthenticationException) {
			return 'AuthenticationError';
		}
		if ($exception instanceof AuthorizationException) {
			return 'AuthenticationError';
		}
		return 'ServerError';
	}

	private function statusCode(\Throwable $exception): int {
		return ErrorStatus::of($exception);
	}

	/** The same user-safe rules the other handlers apply, as one string. */
	private function userMessage(\Throwable $exception): string {
		if ($exception instanceof ValidationException
				|| $exception instanceof AuthenticationException
				|| $exception instanceof AuthorizationException) {
			return $exception->getUserMessage();
		}
		if ($exception instanceof \DisplayableErrorMessage
				|| $exception instanceof \DisplayableErrorMessageNoLog
				|| $exception instanceof \DisplayablePermanentErrorMessage
				|| $exception instanceof \DisplayablePermanentErrorMessageNoLog) {
			return $exception->getMessage();
		}
		return $this->isProduction()
			? 'An error occurred processing your request.'
			: ErrorStatus::shownText($exception);
	}

	private function isProduction(): bool {
		try {
			$settings = Globalvars::get_instance();
			return !$settings->get_setting('show_errors');
		} catch (\Throwable $e) {
			return true;
		}
	}
}

class CliErrorHandler implements ErrorHandlerInterface {
    
    public function handle(\Throwable $exception, ErrorContext $context): ErrorResponse {
        $message = $this->report($exception);
        return new CliResponse($message, 1);
    }
    
    public function supports(ErrorContext $context): bool {
        return $context->isCli();
    }
    
    /**
     * The report for one exception. $watched says whether a person is reading
     * it; left out, that is whether stderr is a terminal.
     */
    public function report(\Throwable $exception, ?bool $watched = null): string {
        $output = "ERROR: " . $exception->getMessage() . "\n";
        $output .= "File: " . $exception->getFile() . "\n";
        $output .= "Line: " . $exception->getLine() . "\n";

        // Off a terminal this report is read by a program: an agent job's
        // result, or a cron log the management node may read. It then says
        // which parameters a query had and where the error was raised, never
        // a bound value or a call's arguments. A person at a terminal gets
        // the full report.
        $watched = $watched ?? self::atTerminal();

        if ($exception instanceof BaseException) {
            $context = $watched ? $exception->getContext() : $exception->getContextNames();
            if (!empty($context)) {
                $output .= "Context: " . print_r($context, true) . "\n";
            }
        }

        if ($this->shouldShowTrace()) {
            $output .= "\nStack Trace:\n";
            $output .= $watched ? $exception->getTraceAsString() : self::traceWithoutArguments($exception);
        }

        return $output;
    }

    /** Is a person reading stderr? Only a terminal counts; when it cannot be told, no. */
    public static function atTerminal(): bool {
        return function_exists('posix_isatty') && defined('STDERR') && @posix_isatty(STDERR);
    }

    /** Each frame as file, line and function: the shape the error log keeps. */
    public static function traceWithoutArguments(\Throwable $exception): string {
        $lines = [];
        foreach ($exception->getTrace() as $i => $frame) {
            $lines[] = '#' . $i . ' ' . ($frame['file'] ?? '[internal function]')
                . (isset($frame['line']) ? '(' . $frame['line'] . ')' : '') . ': '
                . (isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '')
                . ($frame['function'] ?? 'unknown') . '()';
        }
        $lines[] = '#' . count($lines) . ' {main}';
        return implode("\n", $lines);
    }

    private function shouldShowTrace(): bool {
        // Show full stack traces in CLI mode for debugging
        return true;
    }
}