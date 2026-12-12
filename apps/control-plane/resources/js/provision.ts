import axios from "axios";
import { ref } from "vue";
import { confirmAction, notify } from "./feedback";

export function useProvision(url: string, en: boolean) {
    const busy = ref(false);
    async function run(
        action: string,
        fields: object,
        title: string,
        summary: string,
        read = false,
    ) {
        if (busy.value) return;
        busy.value = true;
        try {
            if (
                action !== "preview" &&
                !(await confirmAction(
                    title,
                    summary +
                        "\n\n" +
                        (en
                            ? "Telnet sends credentials in plain text."
                            : "Telnet mengirim kredensial tanpa enkripsi.") +
                        (read
                            ? ""
                            : en
                              ? " Changes affect the live OLT."
                              : " Perubahan berlaku langsung di OLT."),
                    read
                        ? en
                            ? "Read"
                            : "Baca"
                        : en
                          ? "Confirm"
                          : "Konfirmasi",
                    en,
                ))
            )
                return;
            const result = await axios.post(url + "/provision", {
                ...fields,
                action,
                confirm: true,
                request_id: crypto.randomUUID(),
            });
            if (!read && action !== "preview")
                notify(
                    en
                        ? "Command accepted. Verify device status."
                        : "Perintah diterima. Periksa kembali status perangkat.",
                );
            return result.data;
        } catch (e) {
            const res = axios.isAxiosError(e) ? e.response : null;
            const errors: Record<string, string> = {
                login: "Login Telnet gagal. Periksa profil akses.",
                uplink: "Data uplink tidak terbaca. Periksa nama interface dan dukungan firmware.",
                occupied:
                    "PON tidak terverifikasi, atau ID dan seri sudah dipakai di port tujuan.",
                vlan: "VLAN native dilindungi atau status VLAN sudah berubah. Baca ulang port.",
                unsupported_config:
                    "Konfigurasi sumber tidak didukung atau berisi sandi tersamarkan. Salinan dibatalkan.",
                source_changed: "Seri atau posisi ONU sumber berubah.",
                cli: "Respons CLI tidak dikenali. Periksa dukungan perintah pada OLT.",
            };
            notify(
                res?.status === 422
                    ? String(
                          Object.values(res.data.errors ?? {})[0] ??
                              res.data.message,
                      )
                    : [403, 404].includes(res?.status ?? 0)
                      ? en
                          ? "Check access and OLT profile."
                          : "Periksa izin lokasi, profil Telnet dan status OLT."
                      : res?.status === 429
                        ? "Tunggu sebentar sebelum mencoba lagi."
                        : res?.status === 409 && res.data.reason !== "unknown"
                          ? (!en && errors[res.data.reason]) ||
                            (en
                                ? "Request rejected. Refresh and check the target."
                                : "Permintaan ditolak. Muat ulang dan cek target atau konflik data.")
                          : en
                            ? "Unconfirmed result. Check the OLT before retrying."
                            : "Hasil belum pasti. Periksa OLT sebelum mengulang, sebagian perintah mungkin sudah diterapkan.",
                "error",
            );
        } finally {
            busy.value = false;
        }
    }
    return { busy, run };
}
