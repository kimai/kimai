<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Invoice\Renderer;

use App\Invoice\InvoiceModel;
use App\Invoice\RendererInterface;
use App\Model\InvoiceDocument;
use App\Twig\LocaleFormatExtensions;
use App\Twig\TemplateSandbox;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Contracts\Translation\LocaleAwareInterface;

/**
 * @internal
 */
abstract class AbstractTwigRenderer implements RendererInterface
{
    public function __construct(private readonly TemplateSandbox $sandbox)
    {
    }

    protected function renderTwigTemplate(InvoiceDocument $document, InvoiceModel $model, array $options = []): string
    {
        $language = $model->getTemplate()->getLanguage();
        $formatLocale = $model->getFormatter()->getLocale();
        $template = '@invoice/' . basename($document->getFilename());
        $entries = [];
        foreach ($model->getCalculator()->getEntries() as $entry) {
            $entries[] = $model->itemToArray($entry);
        }

        $options = array_merge([
            // model should not be used in the future, but we can likely not remove it
            'model' => $model,
            // new since 1.16.7 - templates should only use the pre-generated values
            'invoice' => $model->toArray(),
            // new since 1.19.5 - templates should only use the pre-generated values
            'entries' => $entries
        ], $options);

        return $this->renderTwigTemplateWithLanguage($template, $options, $language, $formatLocale);
    }

    private function renderTwigTemplateWithLanguage(string $template, array $options = [], ?string $language = null, ?string $formatLocale = null): string
    {
        $previousTranslation = null;
        $previousFormatLocale = null;

        try {
            if ($language !== null) {
                $previousTranslation = $this->switchTranslationLocale($language);
            }
            if ($formatLocale !== null) {
                $previousFormatLocale = $this->switchFormatLocale($formatLocale);
            }

            return $this->sandbox->render($template, $options);
        } finally {
            if ($previousTranslation !== null) {
                $this->switchTranslationLocale($previousTranslation);
            }
            if ($previousFormatLocale !== null) {
                $this->switchFormatLocale($previousFormatLocale);
            }
        }
    }

    private function switchTranslationLocale(string $language): string
    {
        $translator = $this->sandbox->getExtension(TranslationExtension::class)->getTranslator();
        if (!$translator instanceof LocaleAwareInterface) {
            throw new \Exception('Translator is expected to be of type LocaleAwareInterface');
        }
        $previous = $translator->getLocale();
        $translator->setLocale($language);

        return $previous;
    }

    private function switchFormatLocale(string $language): string
    {
        $extension = $this->sandbox->getExtension(LocaleFormatExtensions::class);
        $previous = $extension->getLocale();
        $extension->setLocale($language);

        return $previous;
    }
}
