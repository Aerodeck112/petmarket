<?php

namespace App\Services\Import;

use RuntimeException;

/** Adresa imaginii raspunde 404/410: imaginea nu mai exista la sursa. */
class ImageGone extends RuntimeException {}
