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
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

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
                'constraints' => [new NotBlank(), new Length(max: 255)],
                'empty_data' => ''
            ])
            ->add('decision', EnumType::class, [
                'class' => RedirectDecision::class,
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
