# Changelog

## v1.3.0

### Added
* Laravel 13 and Symfony 8 compatibility, verified with PHP 8.6. The minimum PHP version remains 8.3.
* Integration tests for mailer selection, queueing, Mailgun requests, and the `mail:send` command. Run them with `composer test`.

### Fixed
* Honor explicitly named queues for delayed mail and accept backed enum queue names.
* Use the default Mailgun API endpoint when no endpoint is configured.
* Declare nullable parameters explicitly for compatibility with newer PHP versions.

## v1.2.0

* **Added Laravel 12 Support**

## v1.1.0

* **Enhanced Mail Sending Workflow:**

  Overridden Laravel's `MailManager` and `Mailer` classes to respect the `$mailer` property
on `Mailable` classes, allowing seamless mailer assignment directly within the mailable or
via the `$mailable->mailer($mailerName)` method.

* **Improved Test Email Details:**

  Updated the `mail:send` Artisan command to include the mailer name and queue name
in the test email content, aiding in better debugging and configuration validation.

## v1.0.0

Initial commit.
