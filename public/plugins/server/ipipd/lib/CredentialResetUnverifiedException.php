<?php
namespace server\ipipd\lib;

/** The write may have succeeded, but the follow-up read could not verify it. */
class CredentialResetUnverifiedException extends \DomainException
{
}
