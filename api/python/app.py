from flask import Flask, request, jsonify
import hmac
import json
import os
import subprocess
from urllib.parse import urlparse

app = Flask(__name__)


def _load_env_file():
    """Load key=value pairs from project root .env without external dependencies."""
    env_path = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '.env'))
    values = {}
    if not os.path.isfile(env_path):
        return values
    try:
        with open(env_path, 'r', encoding='utf-8') as f:
            for raw_line in f:
                line = raw_line.strip()
                if not line or line.startswith('#') or '=' not in line:
                    continue
                key, val = line.split('=', 1)
                key = key.strip()
                val = val.strip()
                if len(val) >= 2 and val[0] == val[-1] and val[0] in ('"', "'"):
                    val = val[1:-1]
                values[key] = val
    except OSError:
        pass
    return values


def _get_setting(key, default=''):
    val = os.environ.get(key)
    if val:
        return val
    return _load_env_file().get(key, default)


def _allowed_hosts():
    raw = _get_setting('FFPROBE_ALLOWED_HOSTS', 'cdn.sibeux.my.id,cybeat.sibeux.my.id,sibeux.my.id')
    return {h.strip().lower() for h in raw.split(',') if h.strip()}


def _is_valid_audio_url(file_url):
    if not isinstance(file_url, str):
        return False
    file_url = file_url.strip()
    if not file_url or len(file_url) > 2048 or file_url.startswith('-'):
        return False
    parsed = urlparse(file_url)
    if parsed.scheme not in ('https', 'http'):
        return False
    host = (parsed.hostname or '').lower()
    if not host or host not in _allowed_hosts():
        return False
    return True


@app.route('/')
def index():
    # Route ini ditambahkan khusus agar fitur cPanel "Check availability"
    # mendeteksi respon 200 OK dan tidak memunculkan pesan error 404.
    return "Python API is running!", 200


@app.route('/api/check_codec', methods=['POST'])
def check_codec():
    expected_secret = _get_setting('PYTHON_API_SECRET', '')
    if not expected_secret:
        return jsonify({"error": "service_not_configured"}), 503

    provided_secret = request.headers.get('X-Internal-Api-Key', '')
    if not provided_secret or not hmac.compare_digest(provided_secret, expected_secret):
        return jsonify({"error": "unauthorized"}), 401

    data = request.get_json(silent=True)
    if not isinstance(data, dict) or 'file_url' not in data:
        return jsonify({"error": "Missing 'file_url' parameter"}), 400

    file_url = data.get('file_url')
    if not _is_valid_audio_url(file_url):
        return jsonify({"error": "Invalid 'file_url' parameter"}), 400

    # Never accept ffprobe_path from client input.
    ffprobe_path = _get_setting('FFPROBE_PATH', 'ffprobe')
    if os.path.basename(ffprobe_path) not in ('ffprobe', 'ffprobe.exe'):
        app.logger.error("check_codec misconfigured FFPROBE_PATH basename: %s", os.path.basename(ffprobe_path))
        return jsonify({"error": "service_misconfigured"}), 500

    command = [
        ffprobe_path,
        "-v", "error",
        "-show_streams",
        "-show_format",
        "-print_format", "json",
        "-i",
        file_url.strip(),
    ]

    try:
        result = subprocess.run(
            command,
            capture_output=True,
            text=True,
            encoding='utf-8',
            errors='replace',
            timeout=60,
        )

        if result.returncode != 0:
            app.logger.error(
                "check_codec ffprobe failed (rc=%s, path=%s): %s",
                result.returncode,
                ffprobe_path,
                (result.stderr or '').strip()[:500],
            )
            return jsonify({"error": "ffprobe_failed"}), 500

        metadata = json.loads(result.stdout)
        return jsonify(metadata), 200

    except subprocess.TimeoutExpired:
        app.logger.error("check_codec ffprobe timed out for host=%s", urlparse(file_url.strip()).hostname)
        return jsonify({"error": "ffprobe_timeout"}), 504
    except json.JSONDecodeError as exc:
        app.logger.error(
            "check_codec invalid JSON from ffprobe (%s): %s",
            exc,
            (result.stdout or '').strip()[:500],
        )
        return jsonify({"error": "invalid_ffprobe_output"}), 500
    except Exception:
        app.logger.exception("check_codec unexpected error (ffprobe_path=%s)", ffprobe_path)
        return jsonify({"error": "internal_server_error"}), 500


if __name__ == '__main__':
    app.run(host='127.0.0.1', port=5000)
