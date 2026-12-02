<?php

namespace App\Form;

use App\Entity\RedirectRule;
use App\Enum\RedirectDecision;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * @extends AbstractType<RedirectRule>
 */
class RedirectRuleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('matchingPattern', TextType::class, [
                'label' => new TranslatableMessage('Entities.redirect_rule.pattern'),
                'required' => true,
            ])
            ->add('decision', ChoiceType::class, [
                'choices' => [RedirectDecision::ALLOW, RedirectDecision::WARN, RedirectDecision::BLOCK],
                'choice_label' =>
                    fn (RedirectDecision $d) => new TranslatableMessage("Entities.redirect_rule.decision.{$d->value}"),
                'label' => new TranslatableMessage('Entities.redirect_rule.decision.label'),
                'required' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RedirectRule::class,
        ]);
    }
}
