<?php

namespace App\Form;

use App\Entity\RedirectRule;
use App\Enum\RedirectDecision;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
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
                'label' => new TranslatableMessage('Entities.RedirectRule.pattern'),
                'empty_data' => '',
                'required' => true,
                'attr' => [
                    'placeholder' => 'example.com/*',
                ],
            ])
            ->add('decision', EnumType::class, [
                'class' => RedirectDecision::class,
                'label' => new TranslatableMessage('Entities.RedirectRule.decision.label'),
                'required' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RedirectRule::class,
            'csrf_token_id' => 'redirect-rules',
        ]);
    }
}
