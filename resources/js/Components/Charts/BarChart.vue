<script setup>
/** Minimal SVG bar chart — no chart library needed. Bars are forest green. */
import { computed, ref } from 'vue'

const props = defineProps({
  data: { type: Array, required: true }, // [{label, sales}]
})

const max = computed(() => Math.max(...props.data.map((d) => d.sales), 1))

const bars = computed(() =>
  props.data.map((d, i) => ({
    ...d,
    x: i,
    h: Math.max(4, (d.sales / max.value) * 100),
  }))
)

const fmt = (n) => n.toLocaleString('en-PH', { style: 'currency', currency: 'PHP' })

/* Touch devices have no hover — tap a bar to pin its tooltip. */
const active = ref(-1)
const toggle = (i) => (active.value = active.value === i ? -1 : i)
const summary = computed(() => {
  const total = props.data.reduce((a, d) => a + d.sales, 0)
  return `${props.data.length} days, ${fmt(total)} total, peak ${fmt(max.value)}`
})
</script>

<template>
  <div class="flex h-32 w-full items-end gap-1" role="img" :aria-label="summary">
    <div
      v-for="(b, i) in bars"
      :key="i"
      class="group relative flex h-full flex-1 flex-col justify-end"
      @click="toggle(i)"
    >
      <div
        class="w-full rounded-t-md bg-forest/85 transition-colors duration-150 group-hover:bg-forest group-first:rounded-tl-xl"
        :style="{ height: b.h + '%' }"
      />
      <div class="truncate pt-1 text-[11px] leading-tight text-forest-muted">
        {{ b.label?.split(' ')[1] ?? b.label }}
      </div>
      <div
        class="pointer-events-none absolute -top-7 left-1/2 z-10 -translate-x-1/2 whitespace-nowrap rounded-lg bg-forest-dark px-2 py-1 text-[11px] font-semibold text-white transition-opacity group-hover:opacity-100"
        :class="active === i ? 'opacity-100' : 'opacity-0'"
      >
        {{ b.label }} · {{ fmt(b.sales) }}
      </div>
    </div>
  </div>
</template>
