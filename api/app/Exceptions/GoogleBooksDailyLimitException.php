<?php

namespace App\Exceptions;

/**
 * Google did not say that the book does not exist, only that it answers no more today
 */
class GoogleBooksDailyLimitException extends \RuntimeException {}
