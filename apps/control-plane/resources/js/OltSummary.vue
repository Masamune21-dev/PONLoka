<script setup lang="ts">
import { wibStamp } from "./time";
import { computed } from "vue";
import { Server, Pencil, Cpu } from "@lucide/vue";
import type { DeviceRecord } from "./InventoryEditor.vue";
import type { Connection } from "./OltStatus.vue";
const p = defineProps<{
    device: DeviceRecord & { site: string; last_success_at: string | null };
    connection: Connection | null;
    en: boolean;
    editable: boolean;
}>();
defineEmits<{ edit: [] }>();
const t = (id: string, en: string) => (p.en ? en : id);
const uptime = computed(() => {
    // SNMP TimeTicks are hundredths of a second at the last observation.
    const raw = p.connection?.uptime;
    if (!raw || !/^\d+$/.test(raw) || Number(raw) > 4294967295) return "—";
    const seconds = Math.floor(Number(raw) / 100);
    const parts = [
        Math.floor(seconds / 86400),
        Math.floor(seconds / 3600) % 24,
        Math.floor(seconds / 60) % 60,
        seconds % 60,
    ];
    const units = p.en ? ["d", "h", "m", "s"] : ["h", "j", "m", "d"];
    return parts.map((v, i) => v + units[i]).join(" ");
});
</script>
<template>
    <div class="equipment" :class="{ single: !connection }">
        <section class="panel system" v-if="connection">
            <div class="panel-title">
                <h2>
                    <Cpu />{{ t("Informasi sistem", "System information") }}
                </h2>
                <span class="total">SNMP v2c</span>
            </div>
            <dl>
                <dt>sysName</dt>
                <dd>{{ connection.sys_name || "—" }}</dd>
                <dt>sysDescr</dt>
                <dd class="desc">{{ connection.sys_descr || "—" }}</dd>
                <dt>sysObjectID</dt>
                <dd class="oid">{{ connection.sys_object_id || "—" }}</dd>
                <dt>sysUptime</dt>
                <dd
                    class="uptime"
                    :title="
                        t(
                            'Hari, jam, menit, detik',
                            'Days, hours, minutes, seconds',
                        )
                    "
                >
                    {{ uptime }}
                </dd>
            </dl>
            <div class="stamp">
                {{ t("Data terakhir", "Last observation") }} ·
                {{
                    device.last_success_at
                        ? wibStamp(device.last_success_at, en)
                        : t("Belum tersedia", "Not available yet")
                }}
            </div>
        </section>
        <section class="panel identity">
            <div class="panel-title">
                <h2><Server />{{ device.name }}</h2>
                <button v-if="editable" class="edit-olt" @click="$emit('edit')">
                    <Pencil /> Edit OLT
                </button>
            </div>
            <dl>
                <dt>{{ t("Lokasi", "Site") }}</dt>
                <dd>{{ device.site }}</dd>
                <dt>{{ t("Perangkat", "Device") }}</dt>
                <dd>{{ device.vendor }} {{ device.model }}</dd>
                <template v-if="connection?.ip"
                    ><dt>IP / UDP</dt>
                    <dd>
                        {{ connection.ip }} · {{ connection.port }}
                    </dd></template
                >
                <dt>{{ t("Seri sasis", "Chassis serial") }}</dt>
                <dd>
                    {{ device.detected_serial || device.chassis_serial || "—" }}
                    <small v-if="device.detected_serial" class="source"
                        >SNMP</small
                    >
                </dd>
                <dt>Firmware</dt>
                <dd>
                    {{ device.detected_firmware || device.firmware || "—" }}
                    <small v-if="device.detected_firmware" class="source"
                        >SNMP</small
                    >
                </dd>
                <dt>{{ t("Rak / posisi", "Rack / position") }}</dt>
                <dd>{{ device.rack || "—" }}</dd>
                <template v-if="!connection && !device.inventory_only"
                    ><dt>{{ t("Data terakhir", "Last observation") }}</dt>
                    <dd>
                        {{
                            device.last_success_at
                                ? wibStamp(device.last_success_at, en)
                                : "—"
                        }}
                    </dd></template
                >
            </dl>
            <div class="stamp" v-if="device.inventory_only">
                {{
                    t(
                        "Inventaris manual · Pemantauan belum aktif",
                        "Manual inventory · Monitoring inactive",
                    )
                }}
            </div>
        </section>
    </div>
</template>
<style scoped>
.source {
    display: inline-block;
    background: var(--soft);
    color: var(--accent);
    font-size: 11px;
    padding: 1px 6px;
    border-radius: 5px;
    margin-left: 4px;
}

.equipment {
    display: grid;
    grid-template-columns: minmax(0, 1.26fr) minmax(0, 1fr);
    gap: var(--card-gap);
}
.equipment.single {
    grid-template-columns: minmax(0, 1fr);
}
section {
    display: flex;
    flex-direction: column;
}
.panel-title {
    min-height: 60px;
    flex-wrap: wrap;
    padding: 10px 18px;
}
h2 {
    min-width: 0;
    overflow-wrap: anywhere;
}
h2 svg {
    flex: none;
}
.edit-olt {
    font-size: 13px;
    min-height: 32px;
    padding: 6px 10px;
}
dl {
    grid-template-columns: minmax(114px, 30%) minmax(0, 1fr);
    flex: 1;
    align-content: stretch;
}
dt,
dd {
    padding: 9px 18px;
    align-content: center;
    font-size: 14px;
}
dt {
    padding-right: 0;
}
dd {
    padding-left: 8px;
}
.desc {
    font-weight: 400;
    line-height: 1.45;
}
.oid {
    font-family: "IBM Plex Mono", monospace;
    font-size: 13px;
    font-weight: 400;
}
.uptime {
    color: var(--accent);
    font-variant-numeric: tabular-nums;
}
.stamp {
    padding: 10px 18px;
    font-size: 13px;
    background: var(--soft);
    color: var(--muted);
}
@media (max-width: 980px) {
    .equipment {
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 480px) {
    .panel-title {
        padding: 12px 14px;
    }
    .system .oid {
        font-size: 12px;
    }
    .system dl {
        display: block;
    }
    .system dt {
        padding: 10px 14px 3px;
        font-size: 13px;
    }
    .system dd {
        padding: 0 14px 10px;
        border: 0;
    }
    .identity dt {
        padding-left: 14px;
    }
    .stamp {
        padding: 10px 14px;
    }
}
</style>
