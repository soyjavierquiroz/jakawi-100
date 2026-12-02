const fieldLabels: Record<string, string> = {
    seo_title: 'Título SEO/social',
    seo_description: 'Descripción SEO/social',
    social_image: 'Imagen social',
    name: 'Nombre interno',
    slug: 'Slug único',
    headline: 'Titular',
    headline_emphasis: 'Texto destacado',
    subheadline: 'Descripción editorial',
    reward_display_override: 'Texto complementario del valor',
    acquisition_headline: 'Titular al crear cuenta',
    acquisition_supporting_copy: 'Texto de apoyo',
    eyebrow: 'Texto de apertura',
    campaign_key: 'Clave de campaña',
    hero_path: 'Referencia del visual',
    hero_alt: 'Descripción del visual',
    hero_layout: 'Sección principal',
    density: 'Densidad',
    template_key: 'Plantilla',
    marketing_theme: 'Tema visual',
    default_scope: 'Audiencia al publicar',
    subject_type: 'Tipo de producto',
    subject_id: 'Producto',
    presentation: 'Página de campaña',
    media_mode: 'Contenido visual',
    vsl: 'Video',
    final_cta_headline: 'Titular final',
    final_cta_description: 'Texto de apoyo final',
};

export function landingEditorFieldLabel(key: string): string {
    return (
        fieldLabels[key] ??
        (key.startsWith('vsl.')
            ? 'Configuración de video'
            : 'Configuración de la landing')
    );
}
