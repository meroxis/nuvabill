<?php

namespace App\Tickets;

use RuntimeException;

/**
 * The files of a message could not be saved, for example because the disk is full.
 */
class AttachmentsNotSaved extends RuntimeException {}
