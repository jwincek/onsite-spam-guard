<?php
/**
 * Stand-in for Fluent Forms' validation exception, under its real name, for
 * FluentFormsIntegrationTest. Fluent Forms' submission handlers catch it and
 * answer with its errors and code.
 *
 * @package Onsite_Spam_Guard
 */

declare( strict_types=1 );

namespace FluentForm\Framework\Validator;

class ValidationException extends \Exception {

	/**
	 * The errors Fluent Forms answers with.
	 *
	 * @var array
	 */
	protected $errors = [];

	public function __construct( $message = '', $code = 0, ?\Exception $previous = null, $errors = [] ) {
		$this->errors = $errors;
		parent::__construct( $message, $code, $previous );
	}

	public function errors(): array {
		return $this->errors;
	}
}
