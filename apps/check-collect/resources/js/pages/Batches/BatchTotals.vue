<script setup lang="ts">
import { useBatchDisplay } from './batch-ui';
import type { Totals } from '../../../../../../docs/project/contracts/contracts';

defineProps<{ totals: Totals; location: string }>();
const { amount, range } = useBatchDisplay();
</script>

<template>
    <dl class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <div>
            <dt class="text-sm text-muted-foreground">
                {{ $t('batches.location_public_id') }}
            </dt>
            <dd class="mt-1 font-semibold">{{ location }}</dd>
        </div>
        <div>
            <dt class="text-sm text-muted-foreground">
                {{ $t('batches.count') }}
            </dt>
            <dd class="mt-1 font-semibold tabular-nums">{{ totals.count }}</dd>
        </div>
        <div>
            <dt class="text-sm text-muted-foreground">
                {{ $t('batches.total') }}
            </dt>
            <dd class="mt-1 font-semibold tabular-nums">
                {{ amount(totals.amount_cents) }}
            </dd>
        </div>
        <div>
            <dt class="text-sm text-muted-foreground">
                {{ $t('batches.dates') }}
            </dt>
            <dd class="mt-1 font-semibold tabular-nums">{{ range(totals) }}</dd>
        </div>
    </dl>
</template>
