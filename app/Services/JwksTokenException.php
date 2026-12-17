<?php

namespace App\Services;

/** JWT refusé par JwksTokenDecoder — raison dans getMessage() ('invalid' ou 'unavailable'). */
class JwksTokenException extends \RuntimeException {}
