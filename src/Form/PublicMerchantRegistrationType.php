<?php

namespace App\Form;

use App\Entity\Subscription;
use App\Validator\PasswordPolicy;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class PublicMerchantRegistrationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName', TextType::class, [
                'label' => 'Prénom',
                'constraints' => [new Assert\NotBlank(message: 'Veuillez indiquer votre prénom.')],
            ])
            ->add('lastName', TextType::class, [
                'label' => 'Nom',
                'constraints' => [new Assert\NotBlank(message: 'Veuillez indiquer votre nom.')],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Email',
                'constraints' => [
                    new Assert\NotBlank(message: 'Veuillez indiquer votre email.'),
                    new Assert\Email(message: 'Veuillez saisir un email valide.'),
                ],
            ])
            ->add('phone', TextType::class, [
                'label' => 'Téléphone',
                'required' => false,
            ])
            ->add('companyName', TextType::class, [
                'label' => 'Nom de la boutique',
                'constraints' => [new Assert\NotBlank(message: 'Veuillez indiquer le nom de la boutique.')],
            ])
            ->add('legalForm', ChoiceType::class, [
                'label' => 'Forme juridique',
                'required' => false,
                'placeholder' => 'Choisir…',
                'choices' => [
                    'Entreprise individuelle (EI)' => 'EI',
                    'SARL' => 'SARL',
                    'SAS / SA' => 'SAS',
                    'GIE' => 'GIE',
                    'Association' => 'Association',
                    'Autre' => 'Autre',
                ],
            ])
            ->add('taxId', TextType::class, [
                'label' => 'NINEA / identifiant fiscal',
                'required' => false,
            ])
            ->add('registrationNumber', TextType::class, [
                'label' => 'RCCM',
                'required' => false,
            ])
            ->add('representativeTitle', TextType::class, [
                'label' => 'Qualité du responsable',
                'required' => false,
                'data' => 'Gérant',
            ])
            ->add('address', TextType::class, [
                'label' => 'Adresse',
                'required' => false,
            ])
            ->add('city', TextType::class, [
                'label' => 'Ville',
                'required' => false,
            ])
            ->add('country', TextType::class, [
                'label' => 'Pays',
                'required' => false,
                'data' => 'Sénégal',
            ])
            ->add('plan', ChoiceType::class, [
                'label' => 'Formule',
                'choices' => [
                    'Gratuit' => Subscription::PLAN_FREE,
                    'Basique — 15 000 F / mois' => Subscription::PLAN_BASIC,
                    'Pro — 25 000 F / mois' => Subscription::PLAN_PRO,
                ],
                'data' => Subscription::PLAN_BASIC,
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Les mots de passe ne correspondent pas.',
                'first_options' => [
                    'label' => 'Mot de passe',
                    'help' => 'Au moins 10 caractères, avec une lettre et un chiffre.',
                ],
                'second_options' => [
                    'label' => 'Confirmer le mot de passe',
                ],
                'constraints' => PasswordPolicy::constraints(),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
        ]);
    }
}
