<?php

namespace App\Services;

/** Jeton Facebook refusé — raison dans getMessage() (voir FacebookTokenVerifier). */
class FacebookTokenException extends \RuntimeException {}
