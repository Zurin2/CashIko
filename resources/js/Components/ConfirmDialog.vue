<script setup>
/**
 * Confirmation popup. Replaces `window.confirm()` — a native dialog looks like
 * a browser warning, cannot be themed, and is blocked in some in-app webviews.
 *
 * Usage: `<ConfirmDialog :open="!!pending" :message="pending.message" @cancel="pending = null" @confirm="run" />`
 */
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { AlertTriangle } from 'lucide-vue-next'
import { t } from '@/lib/i18n'

const props = defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, default: '' },
  message: { type: String, default: '' },
  confirmLabel: { type: String, default: '' },
  cancelLabel: { type: String, default: '' },
  /** Danger styling for anything destructive. */
  danger: { type: Boolean, default: true },
  busy: { type: Boolean, default: false },
})

const emit = defineEmits(['confirm', 'cancel'])

const okButton = ref(null)

const onKey = (e) => {
  if (e.key === 'Escape' && !props.busy) emit('cancel')
}

watch(
  () => props.open,
  async (open) => {
    if (open) {
      document.body.style.overflow = 'hidden'
      window.addEventListener('keydown', onKey)
      await nextTick()
      okButton.value?.focus()
    } else {
      window.removeEventListener('keydown', onKey)
      document.body.style.overflow = ''
    }
  },
  { immediate: true }
)

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey)
  document.body.style.overflow = ''
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-150 ease-out"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-100 ease-in"
      leave-to-class="opacity-0"
    >
      <div v-if="open" class="fixed inset-0 z-[60] flex items-center justify-center px-5 print-hide">
        <div class="absolute inset-0 bg-black/55" @click="!busy && emit('cancel')" />

        <div
          role="alertdialog"
          aria-modal="true"
          :aria-label="title || message"
          class="relative z-10 w-full max-w-sm rounded-2xl bg-white p-5 shadow-cardlg"
        >
          <div class="flex items-start gap-3">
            <span
              class="grid h-10 w-10 shrink-0 place-items-center rounded-full"
              :class="danger ? 'bg-red-50 text-red-600' : 'bg-forest/10 text-forest'"
            >
              <AlertTriangle class="h-5 w-5" />
            </span>
            <div class="min-w-0 flex-1 pt-0.5">
              <h2 v-if="title" class="text-base font-bold text-forest-dark">{{ title }}</h2>
              <p class="mt-1 text-sm leading-snug text-forest-muted">{{ message }}</p>
            </div>
          </div>

          <div class="mt-5 flex gap-2">
            <button
              type="button"
              class="h-11 flex-1 rounded-xl bg-cream text-sm font-bold text-forest-dark transition-colors duration-150 hover:bg-warm active:scale-[0.98] disabled:opacity-40"
              :disabled="busy"
              @click="emit('cancel')"
            >
              {{ cancelLabel || t('Cancel') }}
            </button>
            <button
              ref="okButton"
              type="button"
              class="h-11 flex-1 rounded-xl text-sm font-bold text-white transition-colors duration-150 active:scale-[0.98] disabled:opacity-40"
              :class="danger ? 'bg-red-600 hover:bg-red-700' : 'bg-forest hover:bg-forest-dark'"
              :disabled="busy"
              @click="emit('confirm')"
            >
              {{ busy ? t('Working…') : confirmLabel || t('Confirm') }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
