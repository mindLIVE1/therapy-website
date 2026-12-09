<?php

declare(strict_types=1);

namespace TherapyWebsite\Contact;

interface ContactDelivery
{
    public function sendInternal(ContactSubmission $submission): void;

    public function sendConfirmation(ContactSubmission $submission): void;
}
