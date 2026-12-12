"""Local integration harness. No changes to the host web server or system PKI."""
import contextlib
import hashlib
import http.server
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import signal
import ssl
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
APP = ROOT / "apps/control-plane"
ENGINE = ROOT / "engine/target/release/zte-replay"
PROFILES = {"C300": 19161, "C320": 19162}


def openssl(*args):
    subprocess.run(["openssl", *args], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def issue(directory, name, purpose):
    ext = directory / f"{name}.ext"
    ext.write_text(f"basicConstraints=critical,CA:FALSE\nextendedKeyUsage={purpose}\n" +
                   ("subjectAltName=IP:127.0.0.1\n" if purpose == "serverAuth" else ""))
    key = directory / f"{name}.key"
    cert = directory / f"{name}.crt"
    csr = directory / f"{name}.csr"
    openssl("req", "-new", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256",
            "-nodes", "-keyout", key, "-subj", f"/CN={name}", "-out", csr)
    openssl("x509", "-req", "-in", csr, "-CA", directory / "ca.crt", "-CAkey", directory / "ca.key",
            "-CAcreateserial", "-days", "7", "-extfile", ext, "-out", cert)
    return cert, key


def exchange(request):
    response = subprocess.run(["php", "artisan", "lab:exchange", "--no-ansi"], cwd=APP,
                              input=json.dumps(request).encode(), stdout=subprocess.PIPE,
                              stderr=subprocess.DEVNULL, timeout=8, check=True)
    return json.loads(response.stdout)


class AgentRequest(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        prefix = "/internal/agent/v1/"
        if not self.path.startswith(prefix):
            return self.send_error(404)
        route = self.path[len(prefix):]
        if not re.fullmatch(r"leases/(claim|[0-9a-f-]{36}/complete)", route):
            return self.send_error(404)
        if self.headers.get_content_type() != "application/json" or self.headers.get("Transfer-Encoding"):
            return self.send_error(415)
        try:
            length = int(self.headers.get("Content-Length", "-1"))
            if not 1 <= length <= 65536:
                return self.send_error(413)
            body = json.loads(self.rfile.read(length))
            fingerprint = hashlib.sha256(self.connection.getpeercert(binary_form=True)).hexdigest()
            response = exchange(dict(route=route, fingerprint=fingerprint, body=body))
        except (ValueError, subprocess.SubprocessError, RecursionError):
            return self.send_error(400)
        data = json.dumps(response["data"]).encode()
        self.send_response(response["status"])
        self.send_header("Content-Type", "application/json")
        self.send_header("Cache-Control", "no-store")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)


class LabServer(http.server.HTTPServer):
    def get_request(self):
        connection, address = super().get_request()
        connection.settimeout(5)
        try:
            return self.tls.wrap_socket(connection, server_side=True), address
        except OSError:
            connection.close()
            raise


def stop(child):
    if child.poll() is None:
        child.terminate()
        try:
            child.wait(3)
        except subprocess.TimeoutExpired:
            child.kill()
            child.wait()


def serve(directory, cleanup):
    snmpd = os.environ.get("LAB_SNMPD") or shutil.which("snmpd")
    if not snmpd or not ENGINE.exists():
        raise SystemExit("Build the engine and set LAB_SNMPD to a local net-snmp daemon executable.")
    server = cleanup.enter_context(LabServer(("127.0.0.1", 19443), AgentRequest))
    server.timeout = 1
    ca = directory / "ca.crt"
    openssl("req", "-new", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256",
            "-nodes", "-keyout", directory / "ca.key", "-out", ca, "-days", "7",
            "-subj", "/CN=PONLoka ephemeral lab", "-addext", "basicConstraints=critical,CA:TRUE")
    server.tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    server.tls.minimum_version = ssl.TLSVersion.TLSv1_3
    server.tls.verify_mode = ssl.CERT_REQUIRED
    server.tls.load_verify_locations(cafile=ca)
    server.tls.load_cert_chain(*issue(directory, "server", "serverAuth"))
    children = []
    pins = {}
    for model, port in PROFILES.items():
        work = directory / model
        work.mkdir()
        cert, key = issue(directory, model, "clientAuth")
        pins[model] = hashlib.sha256(ssl.PEM_cert_to_DER_cert(cert.read_text())).hexdigest()
        (work / "identity.pem").write_bytes(cert.read_bytes() + key.read_bytes())
        shutil.copy(ca, work)
        community = secrets.token_hex(24)
        (work / "community").write_text(community)
        conf = work / "snmpd.conf"
        conf.write_text(f"agentaddress udp:127.0.0.1:{port}\nsysName LAB-{model}\n"
                        f"rocommunity {community} 127.0.0.1 .1.3.6.1.2.1.1\n")
        child = subprocess.Popen([snmpd, "-f", "-C", "-c", conf, "-p", work / "pid", "-Ln",
                                  *(["-u", "nobody", "-g", "nogroup"] if os.getuid() == 0 else [])],
                                 cwd=work, env={"SNMP_PERSISTENT_DIR": str(work), "MIBS": ""})
        children.append(child)
        cleanup.callback(stop, child)
    time.sleep(.5)
    if any(child.poll() is not None for child in children):
        raise SystemExit("Lab SNMP responder failed to start")
    if exchange(dict(route="enroll", pins=pins))["status"] != 200:
        raise SystemExit("Lab enrollment failed")
    for model in PROFILES:
        child = subprocess.Popen([ENGINE, "--lab-agent", model], cwd=directory / model, env={})
        children.append(child)
        cleanup.callback(stop, child)
    print("Lab started on loopback. Certificates valid for seven days.", flush=True)
    while all(child.poll() is None for child in children):
        server.handle_request()
    raise SystemExit("Lab child exited")


if __name__ == "__main__":
    os.umask(0o077)
    signal.signal(signal.SIGTERM, lambda *_: exit(0))
    with tempfile.TemporaryDirectory(prefix="kv-agent-") as tmp, contextlib.ExitStack() as cleanup:
        serve(Path(tmp), cleanup)
