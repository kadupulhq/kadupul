"""Exercise the RRD Cleaner and spike removal in a dedicated HTTP/MariaDB stack."""
# SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
# SPDX-License-Identifier: GPL-3.0-or-later
from pathlib import Path
from types import SimpleNamespace
import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'Support/Behavior'))
from harness import Harness, Session
from rrd_cleaner_scenarios import verify_rrd_cleaner, verify_spike_removal


def main():
    harness = Harness(SimpleNamespace(project='kadupul-rrdcleaner-review', target='rrdcleaner-review'))
    checks = []

    def check(condition, message):
        if not condition:
            raise AssertionError(message)
        checks.append(message)
        print('PASS ' + message, flush=True)
    try:
        harness.setup()
        session = Session(harness.base)
        session.login('behavior-admin')
        user_id = int(harness.sql("SELECT id FROM user_auth WHERE username='admin'").strip())
        verify_rrd_cleaner(harness, session, user_id, check)
        verify_spike_removal(harness, session, user_id, check)
        print(f'RRD Cleaner and spike removal HTTP integration passed: {len(checks)} checks.', flush=True)
    finally:
        if harness.setup_started:
            harness.compose('down', '--volumes', '--remove-orphans', timeout=120)
        harness.lock.close()


if __name__ == '__main__':
    main()
