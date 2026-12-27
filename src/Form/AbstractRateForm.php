<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form;

use App\Entity\ActivityRate;
use App\Entity\CustomerRate;
use App\Entity\ProjectRate;
use App\Form\Type\UserType;
use App\Form\Type\YesNoType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\NotNull;

abstract class AbstractRateForm extends AbstractType
{
    protected function addFields(FormBuilderInterface $builder, ?string $currency): void
    {
        $builder
            ->add('user', UserType::class, [
                'required' => false,
            ])
            ->add('rate', MoneyType::class, [
                // documentation is for NelmioApiDocBundle
                'documentation' => [
                    'type' => 'number',
                    'description' => 'The rate (eg. 10.5)',
                ],
                'label' => 'rate',
                'attr' => [
                    'autofocus' => 'autofocus'
                ],
                'currency' => $currency,
                'help' => 'help.rate',
                'constraints' => [new NotNull()],
                // null is rejected by the NotNull constraint, but must not reach the non-nullable setter
                'setter' => static function (ActivityRate|CustomerRate|ProjectRate $rate, ?float $value): void {
                    if ($value !== null) {
                        $rate->setRate($value);
                    }
                },
            ])
            ->add('internalRate', MoneyType::class, [
                // documentation is for NelmioApiDocBundle
                'documentation' => [
                    'type' => 'number',
                    'description' => 'The internal rate (eg. 10.0 or 10)',
                ],
                'label' => 'internalRate',
                'currency' => $currency,
                'required' => false,
                'help' => 'help.internalRate',
            ])
            ->add('isFixed', YesNoType::class, [
                'label' => 'fixedRate',
                'help' => 'help.fixedRate',
                'documentation' => [
                    'type' => 'boolean',
                    'description' => 'If "true" each time record gets the same rate, regardless of its duration',
                ],
            ])
        ;

        // API requests are submitted with $clearMissing = false: a missing "rate" would silently
        // keep the entity default of 0, so it is submitted as null to trigger the validation
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (\is_array($data) && !\array_key_exists('rate', $data)) {
                $data['rate'] = null;
                $event->setData($data);
            }
        });
    }
}
