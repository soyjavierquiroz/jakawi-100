<?php

$categories = ['food', 'cafe', 'fitness', 'wellness', 'beauty', 'entertainment', 'nightlife', 'shopping', 'services', 'experiences'];
$categoryLabels = [
    'food'=>'Comida', 'cafe'=>'Café', 'fitness'=>'Fitness', 'wellness'=>'Bienestar',
    'beauty'=>'Belleza', 'entertainment'=>'Entretenimiento', 'nightlife'=>'Salir',
    'shopping'=>'Comprar', 'services'=>'Servicios', 'experiences'=>'Experiencias',
    'cocina-recetas'=>'Cocina y recetas', 'nutricion-habitos'=>'Nutrición y hábitos',
    'negocios-marketing'=>'Negocios y marketing', 'desarrollo-personal'=>'Desarrollo personal',
    'espiritualidad-fe'=>'Espiritualidad y fe', 'astrologia'=>'Astrología',
    'mascotas-animales'=>'Mascotas y animales', 'familia-crianza'=>'Familia y crianza',
    'salud-autocuidado'=>'Salud y autocuidado', 'relaciones-pareja'=>'Relaciones y pareja',
    'finanzas-personales'=>'Finanzas personales', 'comunicacion-habilidades'=>'Comunicación y habilidades',
    'manualidades-creatividad'=>'Manualidades y creatividad', 'fiestas-celebraciones'=>'Fiestas y celebraciones',
];

return [
    'partner_entity_types' => ['organization', 'individual'],
    'partner_types' => ['business', 'professional', 'creator', 'organizer', 'brand', 'other'],
    'location_types' => ['branch', 'venue', 'meeting_point', 'online', 'mobile', 'other'],
    'benefit_types' => ['percentage', 'fixed_amount', 'two_for_one', 'free_item', 'upgrade', 'exclusive_access', 'other'],
    'experience_types' => ['event', 'workshop', 'class', 'tour', 'tasting', 'wellness', 'outdoor', 'cultural', 'social', 'other'],
    'reservation_methods' => ['whatsapp', 'url', 'phone', 'external', 'jakawi', 'none'],
    'experience_reservation_statuses' => ['pending', 'confirmed', 'rejected', 'cancelled'],
    'experience_session_statuses' => ['scheduled', 'cancelled'],
    'experience_partner_roles' => ['organizer', 'host', 'venue', 'sponsor', 'participant', 'creator', 'provider', 'other'],
    'publication_statuses' => ['draft', 'published', 'paused', 'archived'],
    'categories' => $categories,
    'digital_categories' => array_keys($categoryLabels),
    'category_labels' => $categoryLabels,
    'member_profile' => [
        'interests' => ['food', 'cafe', 'fitness', 'wellness', 'beauty', 'entertainment', 'nightlife', 'shopping', 'services', 'experiences'],
        'social_contexts' => ['solo', 'pareja', 'amigos', 'familia'],
        'preferred_days' => ['entre_semana', 'fin_de_semana'],
        'preferred_times' => ['manana', 'tarde', 'noche'],
        'cities' => ['Cochabamba'],
    ],
    'membership' => [
        // Current commercial price lives in AppSetting membership_annual_offer.
        'duration_days' => 365,
        // YYYY-MM-DD in Bolivia; unset until the official launch is established.
        'official_launch_date' => env('JAKAWI_OFFICIAL_LAUNCH_DATE'),
        'currency' => 'BOB',
        'product_key' => 'jakawi_annual',
    ],
    'membership_statuses' => ['active', 'cancelled'],
    'redemption' => [
        'code_ttl_minutes' => 10,
    ],
    'redemption_statuses' => ['pending', 'confirmed', 'expired', 'cancelled'],
    'analytics' => [
        'enabled' => true,
        'visitor_cookie' => env('JAKAWI_ANALYTICS_VISITOR_COOKIE', 'jakawi_visitor_id'),
        'events' => [
            'community_presented', 'community_opened', 'community_snoozed', 'community_declined', 'community_self_reported_joined', 'community_reset',
            'home_view', 'partner_view', 'location_view', 'benefit_view', 'experience_view',
            'social_challenge_view', 'social_challenge_intent_started', 'social_participation_submitted', 'social_participation_validation_result', 'social_challenge_qualified', 'social_challenge_reward_granted',
            'challenge_view', 'challenge_participation_started', 'challenge_entry_submitted', 'challenge_qualified', 'challenge_candidate', 'challenge_reward_granted',
            'opportunity_impression', 'opportunity_opened',
            'redeem_started', 'redeem_confirmed', 'experience_reserve_click', 'maps_click', 'whatsapp_click',
            'journey_intent_started', 'journey_auth_started', 'journey_auth_returned', 'journey_membership_gate_viewed', 'journey_external_exit',
            'anonymous_session_created', 'referral_link_opened', 'referral_shared', 'referral_code_entered', 'signup_completed',
            'partner_payout_completed',
            'reward_created', 'reward_available', 'reward_cancelled',
            'unlock_impression', 'unlock_viewed', 'unlock_interested', 'unlock_commitment_started', 'unlock_committed', 'unlock_commitment_cancelled', 'unlock_shared', 'unlock_referral_opened', 'unlock_referral_committed', 'unlock_referral_fulfilled', 'unlock_goal_reached', 'unlock_revealed', 'unlock_confirmation_requested', 'unlock_confirmed', 'unlock_confirmation_declined', 'unlock_fulfilled', 'unlock_no_show', 'unlock_jp_held', 'unlock_jp_released', 'unlock_jp_bonus_awarded', 'unlock_jp_forfeited',
            'city_viewed', 'city_interest_recorded', 'partner_application_started', 'partner_application_submitted',
            'landing_view', 'landing_cta_click', 'membership_purchase_requested', 'membership_activated', 'benefit_redeemed', 'experience_reserved', 'challenge_joined',
            'external_redirect',
            'membership_view', 'membership_assistance_requested', 'membership_purchase_confirmed', 'membership_returned_to_intent',
        ],
        'maps_sources' => ['location_detail', 'benefit_detail', 'experience_detail'],
    ],
];
