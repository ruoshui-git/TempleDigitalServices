<?php

return [
    'ssr' => ['enabled' => false],
    'pages' => [
        'paths' => [resource_path('js/pages')],
        'extensions' => ['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'],
    ],
    'testing' => ['ensure_pages_exist' => true],
    // Request recording can expose business data outside the application logs.
    'devtools' => ['enabled' => false],
];
