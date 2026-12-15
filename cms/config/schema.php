<?php

declare(strict_types=1);

/**
 * Declarative Code-First Schema & Branding Configuration
 *
 * Adding a new collection or field here automatically updates:
 *   1. REST API endpoints (/api/<collection>)
 *   2. Admin panel CRUD views (/admin/collections/<collection>)
 *   3. Request validation and draft filtering
 */
return [
    'branding' => [
        'name' => getenv('CMS_BRAND_NAME') ?: 'Web Template CMS',
        'tagline' => getenv('CMS_BRAND_TAGLINE') ?: 'Lightweight PHP Headless CMS',
        'accent' => getenv('CMS_ACCENT_COLOR') ?: '#10b981',
        'logoUrl' => getenv('CMS_LOGO_URL') ?: '',
    ],

    'collections' => [
        'pages' => [
            'label' => 'Pages',
            'singular' => 'Page',
            'description' => 'Static pages rendered by Astro SSG with draft support and SEO metadata.',
            'titleField' => 'title',
            'drafts' => true,
            'publicRead' => true,
            'publicCreate' => false,
            'marksDirty' => true,
            'columns' => ['title', 'slug', '_status', 'updatedAt'],
            'fields' => [
                [
                    'name' => 'title',
                    'type' => 'text',
                    'label' => 'Page Title',
                    'required' => true,
                    'placeholder' => 'About Us',
                ],
                [
                    'name' => 'slug',
                    'type' => 'slug',
                    'label' => 'Slug (URL Identifier)',
                    'required' => true,
                    'unique' => true,
                    'from' => 'title',
                    'description' => 'Unique URL path (e.g. "about-us", "pricing")',
                    'placeholder' => 'about-us',
                ],
                [
                    'name' => 'hero',
                    'type' => 'group',
                    'label' => 'Hero Section',
                    'fields' => [
                        [
                            'name' => 'heading',
                            'type' => 'text',
                            'label' => 'Main Heading',
                            'placeholder' => 'Headline displayed at the top of the page',
                        ],
                        [
                            'name' => 'subheading',
                            'type' => 'textarea',
                            'label' => 'Subheading or Summary',
                            'placeholder' => 'Short summary beneath the main heading...',
                        ],
                        [
                            'name' => 'badge',
                            'type' => 'text',
                            'label' => 'Top Badge / Tag',
                            'placeholder' => 'Featured',
                        ],
                    ],
                ],
                [
                    'name' => 'content',
                    'type' => 'richtext',
                    'label' => 'Page Body (Markdown -> Lexical AST)',
                    'description' => 'Supports headings (#), bold (**text**), italic (*text*), lists, quotes, code blocks, links, and images.',
                ],
                [
                    'name' => 'seo',
                    'type' => 'group',
                    'label' => 'SEO Metadata',
                    'fields' => [
                        [
                            'name' => 'metaTitle',
                            'type' => 'text',
                            'label' => 'Meta Title',
                            'placeholder' => 'Custom title tag for search engines',
                        ],
                        [
                            'name' => 'metaDescription',
                            'type' => 'textarea',
                            'label' => 'Meta Description',
                            'placeholder' => 'Concise summary for search results and social previews',
                        ],
                    ],
                ],
            ],
        ],

        'messages' => [
            'label' => 'Messages',
            'singular' => 'Message',
            'description' => 'Public contact form submissions stored securely for admin review.',
            'titleField' => 'email',
            'drafts' => false,
            'publicRead' => false,
            'publicCreate' => true,
            'marksDirty' => false,
            'columns' => ['name', 'email', 'subject', 'createdAt'],
            'fields' => [
                [
                    'name' => 'name',
                    'type' => 'text',
                    'label' => 'Sender Name',
                    'required' => true,
                ],
                [
                    'name' => 'email',
                    'type' => 'email',
                    'label' => 'Email Address',
                    'required' => true,
                ],
                [
                    'name' => 'subject',
                    'type' => 'text',
                    'label' => 'Subject',
                ],
                [
                    'name' => 'message',
                    'type' => 'textarea',
                    'label' => 'Message',
                    'required' => true,
                ],
            ],
        ],
    ],

    'globals' => [
        'deploy' => [
            'label' => 'Deployment / Rebuild Site',
            'description' => 'Triggers a global static rebuild of the website when content editing is finished.',
        ],
    ],
];
