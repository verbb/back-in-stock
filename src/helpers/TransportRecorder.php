<?php
namespace verbb\backinstock\helpers;

use ReflectionMethod;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;
use yii\mail\MailerInterface;
use yii\symfonymailer\Mailer;

/**
 * Stands in for a mailer's transport during one send, to keep the exception it throws. From Craft 5.9.18, the mailer
 * catches that exception and only returns false, which doesn't say whether the message may have been accepted.
 */
class TransportRecorder implements TransportInterface
{
    // Static Methods
    // =========================================================================

    /**
     * Returns null for a mailer whose transport can't be read, so its failures have to be treated as unconfirmed.
     */
    public static function start(MailerInterface $mailer): ?self
    {
        if (!$mailer instanceof Mailer) {
            return null;
        }

        try {
            $recorder = new self($mailer, self::_getTransport($mailer));
            $mailer->setTransport($recorder);

            return $recorder;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The mailer has a public setter for its transport, but its getter is private.
     */
    private static function _getTransport(Mailer $mailer): TransportInterface
    {
        return (new ReflectionMethod(Mailer::class, 'getTransport'))->invoke($mailer);
    }

    /**
     * Only a refusal by the mail server, or a failure before it was given the message, is definite.
     */
    private static function _isDefiniteFailure(Throwable $exception): bool
    {
        if ($exception instanceof HttpTransportException) {
            $statusCode = (int)$exception->getResponse()->getInfo('http_code');

            return $statusCode >= 400 && $statusCode < 500;
        }

        if (!$exception instanceof TransportException) {
            return false;
        }

        // Symfony reconnects after every 100 messages, once the last one has been accepted. A failure there looks the same
        // as one before sending, except that it doesn't come from doSend().
        $isSending = array_filter($exception->getTrace(), fn(array $frame) => ($frame['class'] ?? null) === SmtpTransport::class && $frame['function'] === 'doSend');

        if (!$isSending) {
            return false;
        }

        $isRefused = $exception->getCode() >= 400 && $exception->getCode() < 600;

        return $isRefused || !preg_match('/> DATA\s*$/m', $exception->getDebug());
    }


    // Properties
    // =========================================================================

    private bool $_wasUsed = false;
    private bool $_mayHaveAccepted = false;
    private ?Throwable $_exception = null;


    // Public Methods
    // =========================================================================

    public function __construct(private readonly Mailer $_mailer, private readonly TransportInterface $_transport)
    {
    }

    public function __toString(): string
    {
        return (string)$this->_transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->_wasUsed = true;

        try {
            $sentMessage = $this->_transport->send($message, $envelope);
            $this->_mayHaveAccepted = true;

            return $sentMessage;
        } catch (Throwable $e) {
            // Something else can send through the same mailer, such as a log target emailing this error. Its result can't
            // change what's already uncertain.
            if (!$this->_mayHaveAccepted) {
                $this->_exception = $e;
                $this->_mayHaveAccepted = !self::_isDefiniteFailure($e);
            }

            throw $e;
        }
    }

    /**
     * Puts the mailer's own transport back, unless something else has replaced it since.
     */
    public function stop(): void
    {
        if (self::_getTransport($this->_mailer) === $this) {
            $this->_mailer->setTransport($this->_transport);

            return;
        }

        // The message may have gone through the replacement, which this can't see.
        $this->_mayHaveAccepted = true;
    }

    public function wasUsed(): bool
    {
        return $this->_wasUsed;
    }

    public function getException(): ?Throwable
    {
        return $this->_exception;
    }

    /**
     * Whether nothing given to the transport can have been accepted. Only final once the recorder has stopped.
     */
    public function hasDefinitelyFailed(): bool
    {
        return $this->_exception && !$this->_mayHaveAccepted;
    }
}
