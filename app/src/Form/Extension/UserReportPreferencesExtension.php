<?php

namespace App\Form\Extension;

use App\Entity\User;
use App\Form\ReportTimesType;
use App\Form\UserPreferencesType;
use App\Form\UserType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

class UserReportPreferencesExtension extends AbstractTypeExtension
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public static function getExtendedTypes(): iterable
    {
        return [UserType::class, UserPreferencesType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::PRE_SET_DATA, $this->initialize(...));
        $builder->addEventListener(FormEvents::SUBMIT, $this->applySchedule(...));
    }

    private function initialize(FormEvent $event): void
    {
        $user = $event->getData();
        if (!$user instanceof User) {
            return;
        }

        $form = $event->getForm();
        $inheritsSchedule = $user->getReportTimes() === null && $user->getReportSkipWeekends() === null;
        $form->add('reportScheduleMode', ChoiceType::class, [
            'mapped' => false,
            'required' => false,
            'expanded' => true,
            'placeholder' => false,
            'label' => new TranslatableMessage('Entities.Report.labels.schedule'),
            'choices' => ['domain', 'personal'],
            'choice_label' => fn (string $mode): TranslatableMessage => $mode === 'domain'
                ? new TranslatableMessage('Entities.Report.labels.useDomainSchedule')
                : new TranslatableMessage('Entities.Report.labels.usePersonalSchedule'),
            'data' => $inheritsSchedule ? 'domain' : 'personal',
        ]);
        $form->add('reportTimes', ReportTimesType::class, [
            'mapped' => false,
            'required' => false,
            'data' => $user->getEffectiveReportTimes(),
            'help' => new TranslatableMessage('Entities.Report.help.userTimes'),
        ]);
        $form->add('reportSkipWeekends', CheckboxType::class, [
            'mapped' => false,
            'required' => false,
            'data' => $user->getEffectiveReportSkipWeekends(),
            'false_values' => [null, false, '0'],
            'label' => new TranslatableMessage('Entities.Report.fields.skipWeekends'),
        ]);
    }

    private function applySchedule(FormEvent $event): void
    {
        $user = $event->getData();
        $form = $event->getForm();
        if (!$user instanceof User || !$user->getReport() || !$form->has('reportScheduleMode')) {
            return;
        }

        $mode = $form->get('reportScheduleMode')->getData();
        if ($mode === 'domain') {
            $user->setReportTimes(null);
            $user->setReportSkipWeekends(null);
        } elseif ($mode === 'personal') {
            $timesField = $form->get('reportTimes');
            $times = $timesField->getData();
            if ($times === []) {
                $timesField->addError(new FormError($this->translator->trans(
                    'Entities.Report.errors.personalTimeRequired',
                )));
                return;
            }

            $user->setReportTimes($times);
            $user->setReportSkipWeekends($form->get('reportSkipWeekends')->getData());
        }
    }
}
