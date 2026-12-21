<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Type;

use App\Entity\User;
use App\Model\QuickEntryModel;
use App\Security\RolePermissionManager;
use App\Validator\Constraints\QuickEntryTimesheet;
use DateTime;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Valid;

final class QuickEntryWeekType extends AbstractType
{
    public function __construct(private readonly RolePermissionManager $permissionManager)
    {
    }

    /**
     * Users can have own records for projects and activities, which they cannot access (any longer), e.g. after leaving a team.
     *
     * These are not available in the dropdowns, so the row would be shown without project and could not be saved.
     * Such rows show the existing values, but they cannot be changed.
     */
    private function isLockedRow(?QuickEntryModel $data, ?User $user): bool
    {
        if ($data === null || $user === null || !$data->hasExistingTimesheet()) {
            return false;
        }

        $project = $data->getProject();
        $activity = $data->getActivity();

        if ($project === null || $activity === null) {
            return false;
        }

        return !$this->permissionManager->checkTeamAccessProject($project, $user) || !$this->permissionManager->checkTeamAccessActivity($activity, $user);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $user = $options['user'] instanceof User ? $options['user'] : null;

        $projectOptions = [
            'label' => false,
            'required' => false,
            'join_customer' => true,
            'placeholder' => '',
            'activity_enabled' => true,
            'project_date_start' => $options['start_date'],
            'project_date_end' => $options['end_date'],
        ];

        $builder->add('project', ProjectType::class, $projectOptions);

        $projectFunction = function (FormEvent $event) use ($projectOptions, $user): void {
            /** @var QuickEntryModel|null $data */
            $data = $event->getData();
            if ($data === null || $data->getProject() === null) {
                return;
            }

            if ($this->isLockedRow($data, $user)) {
                $event->getForm()->add('project', ProjectType::class, array_merge($projectOptions, ['choices' => [$data->getProject()], 'disabled' => true]));

                return;
            }

            $projectOptions['projects'] = [$data->getProject()];

            $event->getForm()->add('project', ProjectType::class, $projectOptions);
        };

        $builder->addEventListener(FormEvents::PRE_SET_DATA, $projectFunction);

        $activityOptions = [
            'label' => false,
            'required' => false,
            'placeholder' => '',
        ];

        $builder->add('activity', ActivityType::class, $activityOptions);

        $activityFunction = function (FormEvent $event) use ($activityOptions, $user): void {
            /** @var QuickEntryModel|null $data */
            $data = $event->getData();
            if ($data === null || $data->getActivity() === null) {
                return;
            }

            if ($this->isLockedRow($data, $user)) {
                $event->getForm()->add('activity', ActivityType::class, array_merge($activityOptions, ['choices' => [$data->getActivity()], 'disabled' => true]));

                return;
            }

            $activityOptions['activities'] = [$data->getActivity()];
            $activityOptions['projects'] = [$data->getProject()];

            $event->getForm()->add('activity', ActivityType::class, $activityOptions);
        };
        $builder->addEventListener(FormEvents::PRE_SET_DATA, $activityFunction);

        // make sure to pre-fill the form, so non-global activities can be loaded for the select project
        $activityPreSubmitFunction = function (FormEvent $event) use ($activityOptions, $user): void {
            $model = $event->getForm()->getData();
            if ($model instanceof QuickEntryModel && $this->isLockedRow($model, $user)) {
                // the field is disabled and only knows the existing activity: submitted values are ignored
                return;
            }

            $data = $event->getData();

            if (\is_array($data)) {
                if (!empty($data['project'])) {
                    $activityOptions['projects'] = [$data['project']];
                }

                if (!empty($data['activity'])) {
                    $activityOptions['activities'] = [$data['activity']];
                }
            }

            // exported entries cause the dropdown to be deactivated
            // we need to make sure to fetch the info before the field is replaced
            // see https://github.com/kimai/kimai/issues/5642
            $disabled = $event->getForm()->get('activity')->isDisabled();
            $event->getForm()->add('activity', ActivityType::class, array_merge(['disabled' => $disabled], $activityOptions));
        };
        $builder->addEventListener(FormEvents::PRE_SUBMIT, $activityPreSubmitFunction);

        $builder->add('metaFields', MetaFieldsCollectionType::class);

        $builder->add('timesheets', CollectionType::class, [
            'entry_type' => QuickEntryTimesheetType::class,
            'label' => false,
            'entry_options' => [
                'label' => false,
                'compound' => true,
                'timezone' => $options['timezone'],
                'duration_minutes' => $options['duration_minutes'],
                'duration_hours' => $options['duration_hours'],
            ],
            'allow_add' => true,
            'constraints' => [
                // having "new Valid()," here will trigger constraint violations on activity and project for completely empty rows
                new All(['constraints' => [new QuickEntryTimesheet()]])
            ],
        ]);

        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use ($options): void {
            if ($event->getData() === null && $options['prototype_data'] instanceof QuickEntryModel) {
                $event->setData(clone $options['prototype_data']);
            }
        });

        $builder->addModelTransformer(new CallbackTransformer(
            function ($transformValue) {
                /** @var QuickEntryModel|null $transformValue */
                if ($transformValue === null || $transformValue->isPrototype()) {
                    return $transformValue;
                }

                $project = $transformValue->getProject();
                $activity = $transformValue->getActivity();

                // this case needs to be handled by the validator
                if ($project === null || $activity === null) {
                    return $transformValue;
                }

                $user = $transformValue->getUser();
                foreach ($transformValue->getTimesheets() as $timesheet) {
                    $timesheet->setUser($user);
                    $timesheet->setProject($project);
                    $timesheet->setActivity($activity);
                }

                return $transformValue;
            },
            function ($reverseTransformValue) {
                return $reverseTransformValue;
            }
        ));

        // make sure that duration is mapped back to end field
        $builder->addEventListener(
            FormEvents::SUBMIT,
            function (FormEvent $event): void {
                /** @var QuickEntryModel $data */
                $data = $event->getData();
                $newRecords = $data->getNewTimesheet();

                $user = $data->getUser();
                $project = $data->getProject();
                $activity = $data->getActivity();

                foreach ($newRecords as $record) {
                    $record->setUser($user);
                    if ($project !== null) {
                        $record->setProject($project);
                    }
                    if ($activity !== null) {
                        $record->setActivity($activity);
                    }
                }
            }
        );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => QuickEntryModel::class,
            'timezone' => date_default_timezone_get(),
            'duration_minutes' => null,
            'duration_hours' => 10,
            'start_date' => new DateTime(),
            'end_date' => new DateTime(),
            'prototype_data' => null,
        ]);
    }
}
