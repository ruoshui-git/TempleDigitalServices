<script setup lang="ts">
withDefaults(
    defineProps<{
        audience?: 'staff' | 'member-mobile' | 'kiosk';
        productChinese: string;
        productEnglish: string;
    }>(),
    { audience: 'staff' },
);

const widths = {
    staff: 'max-w-7xl',
    'member-mobile': 'max-w-[560px]',
    kiosk: 'max-w-[960px]',
};
</script>

<template>
    <div :data-tds-audience="audience" class="flex min-h-dvh flex-col">
        <header class="border-b bg-card">
            <div
                :class="widths[audience]"
                class="mx-auto flex flex-wrap items-center justify-between gap-4 px-4 py-3 sm:px-6"
            >
                <p class="font-semibold">
                    <span lang="zh-CN">{{ productChinese }}</span>
                    <small
                        class="ms-2 font-normal text-muted-foreground"
                        lang="en"
                        >· {{ productEnglish }}</small
                    >
                </p>
                <slot v-if="audience === 'staff'" name="actions" />
                <p v-else-if="audience === 'kiosk'" aria-live="polite">
                    <slot name="status" />
                </p>
            </div>
        </header>
        <main
            :class="widths[audience]"
            class="mx-auto w-full flex-1 px-4 py-6 sm:px-6 sm:py-8"
        >
            <slot />
        </main>
    </div>
</template>
