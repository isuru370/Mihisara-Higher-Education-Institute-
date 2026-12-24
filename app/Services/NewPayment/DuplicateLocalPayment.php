<?php

namespace App\Services\NewPayment;

/** The browser sent a payment (local_uuid) that is already saved. */
class DuplicateLocalPayment extends \RuntimeException
{
}
