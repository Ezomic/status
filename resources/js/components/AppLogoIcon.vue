<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <!-- The line of public/favicon.svg, without its tile. -->
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="3 3 34 34"
        :class="className"
        v-bind="$attrs"
    >
        <path
            fill="none"
            stroke="currentColor"
            stroke-width="3.5"
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M5 21h9l3-8 4 14 3-6h11"
        />
    </svg>
</template>
