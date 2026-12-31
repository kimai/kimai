<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Type;

use App\Entity\Timesheet;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class QuickEntryTimesheetType extends AbstractType
{
    public function __construct(private readonly Security $security)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $durationOptions = [
            'label' => false,
            'required' => false,
            'attr' => [
                'placeholder' => '0:00',
            ],
            'icon' => null,
            'parse_mode' => DurationType::PARSE_MODE_INTEGER_MINUTES,
        ];

        $duration = $options['duration_minutes'];
        if ($duration !== null && (int) $duration > 0) {
            $durationOptions = array_merge($durationOptions, [
                'preset_minutes' => $duration
            ]);
        }

        $duration = $options['duration_hours'];
        if ($duration !== null && (int) $duration > 0) {
            $durationOptions = array_merge($durationOptions, [
                'preset_hours' => $duration,
            ]);
        }

        $builder->add('duration', DurationType::class, $durationOptions);

        // remembers whether the record was running when the form was rendered,
        // so a record stopped after rendering is not deleted on submit
        $builder->add('was_running', HiddenType::class, [
            'mapped' => false,
            'data' => '0',
        ]);

        $originalEnd = null;
        $originalDuration = null;

        $builder->addEventListener(
            FormEvents::POST_SET_DATA,
            function (FormEvent $event) use ($durationOptions, &$originalEnd, &$originalDuration): void {
                /** @var Timesheet|null $data */
                $data = $event->getData();
                if (null === $data || $data->isRunning()) {
                    $event->getForm()->get('duration')->setData(null);
                }

                $event->getForm()->get('was_running')->setData(null !== $data && $data->isRunning() ? '1' : '0');
                $originalEnd = $data?->getEnd();
                $originalDuration = $data?->getDuration(false);

                $isNew = true;
                $disable = false;

                // let's disable certain fields, to prevent validation issues
                if ($data instanceof Timesheet) {
                    // do not allow editing of certain fields
                    if (!$this->security->isGranted('edit', $data)) {
                        $disable = true;
                    }
                    // prevent adding values to empty cells, if the user cannot create timesheets
                    if ($data->getId() === null && !$this->security->isGranted('create', $data)) {
                        $disable = true;
                    }

                    $isNew = $data->getId() === null;
                }

                if ($disable) {
                    // do not call $event->getForm()->remove() this would change the field order
                    $event->getForm()->add('duration', DurationType::class, array_merge(['disabled' => true], $durationOptions));

                    $mainForm = $event->getForm()->getParent()?->getParent();
                    if ($mainForm === null) {
                        return;
                    }

                    foreach($mainForm->all() as $key => $child) {
                        if ($key === 'timesheets') {
                            continue;
                        }
                        if ($child->isDisabled() || $isNew) {
                            continue;
                        }
                        $type = \get_class($child->getConfig()->getType()->getInnerType());
                        // do not call $mainForm->remove() this would change the field order
                        $mainForm->add($key, $type, array_merge($child->getConfig()->getOptions(), ['disabled' => true]));
                    }
                }
            }
        );

        // make sure that duration is mapped back to end field
        $builder->addEventListener(
            FormEvents::SUBMIT,
            function (FormEvent $event) use (&$originalEnd, &$originalDuration): void {
                /** @var Timesheet $data */
                $data = $event->getData();
                $duration = $data->getDuration(false);
                try {
                    if (null === $duration && '1' === $event->getForm()->get('was_running')->getData()) {
                        // the record was running when the form was rendered and was submitted
                        // with an empty duration: it may have been stopped in the meantime,
                        // so restore the values loaded for this request instead of clearing
                        // the duration, which would make the controller delete the record.
                        // If it is still running, the original end is null and nothing is
                        // restored, so the controller saves it like any running record and
                        // project, activity and meta field changes are kept.
                        if (null !== $originalEnd) {
                            $data->setEnd($originalEnd);
                            $data->setDuration($originalDuration);
                        }
                    } elseif (null !== $duration) {
                        // an explicitly entered duration is a normal edit, no protection needed
                        $event->getForm()->get('was_running')->setData('0');
                        $duration += $data->getBreak();
                        $end = clone $data->getBegin();
                        $end->modify('+ ' . abs($duration) . ' seconds');
                        $data->setEnd($end);
                    } else {
                        $data->setDuration(null);
                    }
                } catch (\Exception $e) {
                    $event->getForm()->addError(new FormError($e->getMessage()));
                }
            }
        );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Timesheet::class,
            'timezone' => date_default_timezone_get(),
            'duration_minutes' => null,
            'duration_hours' => 10,
        ]);
    }
}
