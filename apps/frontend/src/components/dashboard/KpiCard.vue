<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { cn, formatNumber } from '@/lib/utils'
import Card from '@/components/ui/Card.vue'
import {
  IconRouter as Router,
  IconBroadcast as Radio,
  IconWifi as Wifi,
  IconUsers as Users,
  IconTicket as Ticket,
  IconBolt as Zap,
  IconPlugOff as Trash2,
  IconWifiOff as WifiOff,
  IconVideo as Camera,
  IconClipboardText as ClipboardList,
  IconUrgent as Siren,
} from '@tabler/icons-vue'

const props = defineProps<{
  label: string
  value: number
  total?: number
  open?: number | null
  clear?: number | null
  clearHint?: string | null
  splitStatus?: boolean
  color: string
  icon: string
  delay?: number
  topName?: string | null
  topCount?: number | null
  to?: string | null
}>()

const iconMap: Record<string, typeof Router> = {
  router: Router,
  'router-off': WifiOff,
  olt: Radio,
  'olt-off': Radio,
  onu: Wifi,
  pppoe: Wifi,
  'pppoe-off': WifiOff,
  users: Users,
  ticket: Ticket,
  activation: Zap,
  dismantle: Trash2,
  cctv: Camera,
  noc: ClipboardList,
  gamas: Siren,
}

const colorMap: Record<string, { bg: string; text: string; icon: string; ring: string }> = {
  success: { bg: 'bg-success/10', text: 'text-success', icon: 'text-success', ring: 'ring-success/20' },
  danger: { bg: 'bg-danger/10', text: 'text-danger', icon: 'text-danger', ring: 'ring-danger/20' },
  warning: { bg: 'bg-warning/10', text: 'text-warning', icon: 'text-warning', ring: 'ring-warning/20' },
  info: { bg: 'bg-info/10', text: 'text-info', icon: 'text-info', ring: 'ring-info/20' },
  primary: { bg: 'bg-primary/10', text: 'text-primary', icon: 'text-primary', ring: 'ring-primary/20' },
}

const colors = computed(() => colorMap[props.color] ?? colorMap.primary)
const Icon = computed(() => iconMap[props.icon] ?? Router)
const showSplit = computed(() => Boolean(props.splitStatus))
const percentage = computed(() =>
  props.total ? Math.round((props.value / props.total) * 100) : null,
)
</script>

<template>
  <component
    :is="to ? RouterLink : 'div'"
    :to="to || undefined"
    :class="to ? 'block rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40' : undefined"
  >
    <Card
      :hover="true"
      padding="sm"
      :class="cn('animate-slide-up', to && 'cursor-pointer transition hover:ring-1 hover:ring-primary/20')"
      :style="{ animationDelay: `${delay ?? 0}ms` }"
    >
      <div class="flex items-start justify-between">
        <div :class="cn('flex h-10 w-10 items-center justify-center rounded-xl', colors.bg)">
          <component :is="Icon" :class="cn('h-5 w-5', colors.icon)" />
        </div>
        <span v-if="percentage !== null" :class="cn('text-xs font-medium', colors.text)">
          {{ percentage }}%
        </span>
      </div>

      <div class="mt-3">
        <p class="text-xs font-medium text-muted">{{ label }}</p>

        <div v-if="showSplit" class="mt-2 grid grid-cols-2 gap-2">
          <div class="rounded-lg bg-danger/20 px-2 py-1.5">
            <p class="text-[10px] font-medium uppercase tracking-wide text-danger">On Progress</p>
            <p class="text-xl font-bold tracking-tight text-danger">{{ formatNumber(open ?? 0) }}</p>
          </div>
          <div class="rounded-lg bg-success/10 px-2 py-1.5">
            <p class="text-[10px] font-medium uppercase tracking-wide text-success" :title="clearHint ?? undefined">Clear</p>
            <p class="text-xl font-bold tracking-tight text-success">{{ formatNumber(clear ?? 0) }}</p>
          </div>
        </div>
        <p v-else :class="cn('mt-1 text-2xl font-bold tracking-tight', colors.text)">
          {{ formatNumber(value) }}
        </p>

        <p
          v-if="topName"
          class="mt-2 truncate rounded-lg bg-muted/40 px-2 py-1 text-[11px] font-medium text-foreground"
          :title="`${topName} (${topCount ?? 0})`"
        >
          👑 {{ topName }}
          <span class="text-muted">({{ topCount ?? 0 }})</span>
        </p>
        <p v-else class="mt-2 text-[11px] text-muted/70">Belum ada top performer</p>
      </div>
    </Card>
  </component>
</template>
