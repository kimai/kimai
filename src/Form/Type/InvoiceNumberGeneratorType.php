<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Type;

use App\Invoice\InvoiceService;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Custom form field type to select an invoice number generator.
 */
final class InvoiceNumberGeneratorType extends AbstractType
{
    public function __construct(private InvoiceService $invoiceService)
    {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $renderer = [];
        foreach ($this->invoiceService->getNumberGenerator() as $generator) {
            $renderer[$generator->getId()] = $generator->getId();
        }

        $resolver->setDefaults([
            'label' => 'invoice_number_generator',
            'choices' => $renderer,
            'choice_label' => function ($renderer): string {
                return 'invoice_number_generator.' . $renderer;
            },
            'search' => false,
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
