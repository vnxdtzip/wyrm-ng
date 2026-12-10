# PlatformIO extra script (esp32s3-dev): reboot the chip after uploading over
# the ESP32-S3 native USB port (USB-Serial-JTAG).
#
# On Windows the RTS "hard reset" leaves the S3 in download mode ("waiting for
# download"), so the new firmware does not start. An RTC watchdog reset boots
# it, but esptool's own `--after watchdog-reset` then exits with an error when
# the port re-enumerates, making a good upload look FAILED. This post-upload
# step does the watchdog reset itself and ignores that expected error.

import subprocess

Import("env")  # noqa: F821 (provided by PlatformIO/SCons)


def _watchdog_reset(source, target, env):
    port = env.subst("$UPLOAD_PORT")
    if not port:
        return None
    print("Rebooting via watchdog reset (native USB)...")
    subprocess.run(
        [env.subst("$PYTHONEXE"), "-m", "esptool", "--chip", "esp32s3", "--port", port,
         "--after", "watchdog-reset", "read-mac"],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
        check=False,  # the port disappears during the reset: non-zero exit is expected
    )
    return None


env.AddPostAction("upload", _watchdog_reset)  # noqa: F821
