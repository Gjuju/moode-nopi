# Troubleshooting

Tips for specific hardware running moode-nopi. Every case below was met on a real
machine; the *Status* line says how far the fix has been checked.

These are hardware or Debian matters, so `install.sh` does not handle them: a fix that
helps one board could harm another.

**No sound**

- [No sound: find where it stops](#no-sound-find-where-it-stops)
- [Orange Pi 3 LTS: headphone jack is silent](#orange-pi-3-lts-headphone-jack-is-silent)

**Other**

- [Boot waits about 30 seconds after removing the swap partition](#boot-waits-about-30-seconds-after-removing-the-swap-partition)
- [Orange Pi 3 LTS: no Ethernet after boot](#orange-pi-3-lts-no-ethernet-after-boot)
- [Mini-PC: coil whine](#mini-pc-coil-whine)

Your case is not here? See [SUPPORT.md](./SUPPORT.md).

---

## No sound: find where it stops

> **Read this first.** MPD, the renderers, the equalizers and CamillaDSP all play
> through the same ALSA chain, so one wrong change can silence everything or play at
> full volume.
>
> - Do not edit the files in `/etc/alsa/conf.d/`, and do not create `/etc/asound.conf`
>   or `~/.asoundrc`. moOde manages this chain.
> - Do not run `alsactl init`: it resets the mixer of the card.
> - Do not install PulseAudio or PipeWire: they can take the sound card away from moOde.
> - Turn your amplifier down, and do not wear headphones during a test.

### 1. Check moOde first

In **Configure → Audio**:

- **Output device** is the one you are listening to. After a fresh install, it is not.
- **Volume type** is *Software* if your DAC has no hardware volume control.
- CamillaDSP, the equalizers and Crossfeed are off while you test.

### 2. Look at the card (changes nothing)

```bash
cat /proc/asound/cards
```

The card name is between the brackets, for example `[D10s           ]`. Use it in place
of `CARD` in all the commands below. Prefer the name to the number, which can change
after a reboot.

```bash
amixer -c CARD scontents
```

Look for a playback control that is `[off]`, or at `0%`.

### 3. Test the card without moOde

Stop the playback in moOde and disconnect any renderer (Bluetooth, AirPlay…), then:

```bash
speaker-test -D plughw:CARD -c 2 -t wav -l 1
```

This plays directly to the card and skips the moOde chain. **The moOde software volume
does not apply, so it can be loud.**

| Result | Meaning |
|--------|---------|
| You hear a voice | The card works. Go back to step 1, the problem is in the moOde settings. |
| Silence, no error | The card receives the sound, but something in its mixer may be muted. Go to step 4. |
| `Device or resource busy` | Something is still playing. Stop it and try again. |

A card with several outputs (HDMI, for example) may need its device number:
`plughw:CARD,3`. `aplay -l` lists them.

### 4. Change one control at a time

First save the current state of the card, so you can go back:

```bash
sudo alsactl -f ~/alsa-before.state store CARD
```

Turn on one muted control, then run the test of step 3 again:

```bash
amixer -c CARD sset 'CONTROL NAME' on
```

Leave alone the control that moOde uses for the volume. This command shows its name:

```bash
grep 'ALSA mixer' /var/log/moode.log
```

If it did not help, go back to the saved state before trying something else:

```bash
sudo alsactl -I -f ~/alsa-before.state restore CARD
```

### 5. Keep the change

Only when the sound is right. Always give the card name, otherwise the state of every
card is saved:

```bash
sudo alsactl store CARD
```

Without this step, the old state can come back at the next boot.

---

## Orange Pi 3 LTS: headphone jack is silent

- **Hardware:** Orange Pi 3 LTS (Allwinner H6, AC200 audio codec), Armbian Trixie.
- **Symptom:** moOde plays normally, but nothing comes out of the 3.5 mm jack.
- **Cause:** the `DAC I2S` switch of the codec is off by default. All the volumes look
  correct, so it is easy to miss.
- **Status:** fixed on a real board (September 2026).

Find the name of the `ac200` card with `cat /proc/asound/cards`, save its state
([step 4](#4-change-one-control-at-a-time) above), then:

```bash
amixer -c CARD sset 'DAC I2S' on
```

If you hear the music, keep the change:

```bash
sudo alsactl store CARD
```

---

## Boot waits about 30 seconds after removing the swap partition

- **Hardware:** any Debian PC whose swap partition was removed after the installation.
- **Symptom:** the boot stops for about 30 seconds before the system starts.
- **Cause:** Debian still looks for the old swap partition, to resume from hibernation.
- **Status:** cause confirmed on a BMax B1 (December 2026). The time gained has not been
  measured yet.

Check that no swap is active. This must show only the header line:

```bash
cat /proc/swaps
```

Then look at the resume setting:

```bash
cat /etc/initramfs-tools/conf.d/resume
```

If it shows `RESUME=UUID=...`, disable it:

```bash
echo "RESUME=none" | sudo tee /etc/initramfs-tools/conf.d/resume
sudo update-initramfs -u
sudo reboot
```

To avoid this on a new installation, do not create a swap partition: see
[INSTALL.md](./INSTALL.md#2-install-debian-13-the-important-choices).

---

## Orange Pi 3 LTS: no Ethernet after boot

- **Hardware:** Orange Pi 3 LTS (YT8531 Ethernet chip), Armbian Trixie.
- **Symptom:** sometimes, `eth0` is missing or stays down after a boot. The kernel log
  shows `cannot attach to PHY`:

  ```bash
  sudo dmesg | grep -i phy
  ```

- **Cause:** the Ethernet chip did not start correctly. A reboot does not reset it.
- **Status:** seen on a real board (June 2026). There is no permanent fix.

Cut the power:

1. Shut down with `sudo poweroff`.
2. Unplug the power supply and wait 10 seconds.
3. Plug it back in.

---

## Mini-PC: coil whine

- **Hardware:** seen on a fanless Intel Celeron N4000 mini-PC.
- **Symptom:** a faint high-pitched noise from the PC itself, not from the speakers.
- **Cause:** the deep sleep states of the processor.
- **Status:** much quieter on a real machine (December 2026), but a very faint noise
  remains. No extra power use measured at idle. Not compared during playback.

This only applies to Intel processors. Open the GRUB settings:

```bash
sudo nano /etc/default/grub
```

Add `intel_idle.max_cstate=2` at the end of `GRUB_CMDLINE_LINUX_DEFAULT`, inside the
quotes, and keep what is already there. For example:

```text
GRUB_CMDLINE_LINUX_DEFAULT="quiet intel_idle.max_cstate=2"
```

Then:

```bash
sudo update-grub
sudo reboot
```

To undo it, remove the option and run the same two commands.
