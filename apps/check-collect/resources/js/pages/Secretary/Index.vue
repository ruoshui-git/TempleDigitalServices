<script setup lang="ts">
import BatchList from '../Batches/BatchList.vue';
import type {
    BatchRow,
    Page,
} from '../../../../../../docs/project/contracts/contracts';

defineProps<Page<BatchRow>>();
</script>

<template>
    <BatchList
        :items="items"
        :page="page"
        :per_page="per_page"
        :total="total"
        secretary
    />
</template>
