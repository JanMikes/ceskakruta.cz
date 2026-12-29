<?php

declare(strict_types=1);

namespace CeskaKruta\Web\FormType;

use CeskaKruta\Web\FormData\ChangePasswordFormData;
use CeskaKruta\Web\Value\PasswordLength;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\Length;

/**
 * @extends AbstractType<ChangePasswordFormData>
 */
class ChangePasswordFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $minLength = $options['min_length'];
        assert(is_int($minLength) && $minLength > 0);

        if ($options['ask_current_password'] === true) {
            $builder->add('current_password', PasswordType::class, [
                'mapped' => false,
                'label' => 'Současné heslo',
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [new UserPassword(message: 'Současné heslo není správné.')],
            ]);
        }

        $builder
            ->add('password', PasswordType::class, [
                'required' => true,
                'label' => 'Nové heslo',
                'attr' => ['autocomplete' => 'new-password'],
                'help' => $minLength > PasswordLength::MIN_CUSTOMER ? sprintf('Alespoň %d znaků.', $minLength) : null,
                'constraints' => [new Length(min: $minLength)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ChangePasswordFormData::class,
            'min_length' => PasswordLength::MIN_CUSTOMER,
            // Not in the form for a forgotten password
            'ask_current_password' => false,
        ]);
        $resolver->setAllowedTypes('min_length', 'int');
        $resolver->setAllowedTypes('ask_current_password', 'bool');
    }
}
