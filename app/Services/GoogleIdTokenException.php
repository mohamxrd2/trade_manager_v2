<?php

namespace App\Services;

/** ID token Google refusé — raison dans getMessage() (voir GoogleIdTokenVerifier). */
class GoogleIdTokenException extends \RuntimeException {}
