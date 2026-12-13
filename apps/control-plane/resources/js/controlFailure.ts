// Surface only known failure stages, never a terminal transcript.
const reasons = {
    cli_profile: [
        "Profil CLI Telnet belum lengkap.",
        "Incomplete Telnet CLI profile.",
    ],
    cli_connect: [
        "Koneksi Telnet ke OLT gagal.",
        "Could not connect to the OLT via Telnet.",
    ],
    login_failed: [
        "Login CLI gagal atau akses konfigurasi tidak tersedia.",
        "CLI login failed or configuration privileges are missing.",
    ],
    cli_detail: [
        "CLI gagal membaca detail ONU.",
        "CLI could not read ONU details.",
    ],
    cli_identity: [
        "Interface atau nomor seri tidak terbaca dari CLI.",
        "CLI output is missing the interface or serial.",
    ],
    cli_config: [
        "Prompt konfigurasi OLT tidak terkonfirmasi. Periksa respons CLI.",
        "Configuration prompt not confirmed. Check the CLI response.",
    ],
    cli_rejected: [
        "Respons CLI saat masuk mode konfigurasi tidak diterima. Periksa pesan OLT dan izin akun.",
        "Unexpected CLI response entering configuration mode. Check OLT messages and account permissions.",
    ],
    cli_config_warning: [
        "OLT memberi peringatan saat masuk mode konfigurasi. Periksa sesi CLI lain sebelum melanjutkan.",
        "OLT warning entering configuration mode. Check other CLI sessions before proceeding.",
    ],
    cli_port: [
        "CLI gagal masuk ke port PON. Periksa slot, port, dan izin akun.",
        "Could not enter the PON interface. Check the slot, port and CLI privileges.",
    ],
    verify_failed: [
        "Verifikasi SNMP atau pemeriksaan ulang akses gagal.",
        "SNMP verification or access recheck failed.",
    ],
    mismatch: [
        "Identitas, penempatan, atau status ONU berubah. Muat ulang data.",
        "ONU identity, placement or state changed. Refresh the data.",
    ],
    unavailable: [
        "Periksa profil akses dan koneksi OLT.",
        "Check the access profile and OLT connection.",
    ],
};
export function controlFailure(status: unknown, en: boolean) {
    if (typeof status !== "string" || !Object.hasOwn(reasons, status)) return;
    const reason = reasons[status as keyof typeof reasons];
    return en
        ? "Command not sent. " + reason[1]
        : "Perintah tidak dikirim. " + reason[0];
}
