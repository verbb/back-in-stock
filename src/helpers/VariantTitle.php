<?php
namespace verbb\backinstock\helpers;

use Craft;
use craft\helpers\ArrayHelper;
use craft\mail\Message;
use craft\web\twig\AllowedInSandbox;
use craft\web\twig\SafeHtml;

use Stringable;

use Twig\Extension\EscaperExtension;

/**
 * A variant's title for the body of a System Message. Craft renders the body once for the email's text part and once for
 * its HTML, then runs the HTML through Markdown, which takes the asterisks out of “Poster 50*70 / 60*90 cm”.
 *
 * Backslashes would stop that, but they'd show in the text part. So the title is plain text there, and HTML entities in
 * the HTML part, which Markdown leaves alone and an email app shows as the original characters.
 *
 * The title is read when it's printed, so it follows a `variant` that an event listener puts in the message's variables.
 */
class VariantTitle implements SafeHtml, Stringable
{
    // Public Methods
    // =========================================================================

    public function __construct(private Message $message)
    {
    }

    #[AllowedInSandbox]
    public function __toString(): string
    {
        $title = (string)ArrayHelper::getValue($this->message->variables ?? [], 'variant.title');

        // Craft turns Twig's escaping off while it renders the subject and the text part.
        $strategy = Craft::$app->getView()->getTwig()->getExtension(EscaperExtension::class)->getDefaultStrategy('');

        if ($strategy === false) {
            return $title;
        }

        // Every ASCII symbol, which covers HTML as well as Markdown, including `10.` and `+` at the start of a line.
        return (string)preg_replace_callback('/[!-\/:-@\[-`{-~]/', fn(array $matches) => '&#' . ord($matches[0]) . ';', $title);
    }
}
