<?php
/**
 * Configuration additionnelle du thème « The Institution ».
 *
 * Réglages exposés dans Admin → Sites → Thème → Configurer.
 */

return [
    'element_groups' => [
        'appearance' => 'Apparence',
        'ai' => 'Assistant IA',
    ],
    'elements' => [
        'default_dark_mode' => [
            'name' => 'default_dark_mode',
            'type' => 'checkbox',
            'options' => [
                'element_group' => 'appearance',
                'label' => 'Mode sombre par défaut',
                'info' => 'Si coché, le thème s\'ouvre en mode sombre. Le visiteur peut basculer via le bouton en haut à droite.',
            ],
            'attributes' => [
                'value' => true,
            ],
        ],
        'homepage_hero_title' => [
            'name' => 'homepage_hero_title',
            'type' => 'text',
            'options' => [
                'element_group' => 'appearance',
                'label' => 'Titre du hero (page d\'accueil)',
                'info' => 'Par défaut : « La doctrine au clair. ».',
            ],
            'attributes' => [
                'value' => 'La doctrine au clair.',
            ],
        ],
        'homepage_hero_lead' => [
            'name' => 'homepage_hero_lead',
            'type' => 'textarea',
            'options' => [
                'element_group' => 'appearance',
                'label' => 'Sous-titre du hero',
            ],
            'attributes' => [
                'rows' => 3,
                'value' => 'Explorez la Ligne de l\'Humanité, les enseignements du mouvement et les études prophétiques. L\'assistant répond en citant ses sources.',
            ],
        ],
        'show_ai_composer_on_home' => [
            'name' => 'show_ai_composer_on_home',
            'type' => 'checkbox',
            'options' => [
                'element_group' => 'ai',
                'label' => 'Afficher le composer IA sur la page d\'accueil',
            ],
            'attributes' => [
                'value' => true,
            ],
        ],
    ],
];
