# Troubleshooting

Tips for specific hardware running moode-nopi. Every case below was met on a real
machine; the *Status* line says how far the fix has been checked.

These are hardware or Debian matters, so `install.sh` does not handle them: a fix that
helps one board could harm another.

**No sound**

- [No sound: find where it stops](#no-sound-find-where-it-stops)
- [PC with an ES8336 codec: built-in output is silent](#pc-with-an-es8336-codec-built-in-output-is-silent)
- [Orange Pi 3 LTS: headphone jack is silent](#orange-pi-3-lts-headphone-jack-is-silent)

**Sound too loud**

- [Orange Pi 3 LTS: headphone jack is far too loud and distorted](#orange-pi-3-lts-headphone-jack-is-far-too-loud-and-distorted)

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

## PC with an ES8336 codec: built-in output is silent

- **Hardware:** PC whose built-in sound card is named `sofessx8336` in
  `/proc/asound/cards`. Seen on a BMax B1 (Celeron N3350).
- **Symptom:** moOde plays normally, but the headphone output is silent. A test may
  only give a click at the beginning and at the end.
- **Cause:** the codec has its own mixer, and it was left muted: its DAC volume is at 0
  and its output switches are off. The moOde volume does not control them.
- **Status:** fixed on a BMax B1 (December 2026).

Stop the playback, take off your headphones, and save the current state:

```bash
sudo alsactl -f ~/alsa-before.state store sofessx8336
```

Turn on the output, with a low DAC volume to begin with:

```bash
amixer -c sofessx8336 cset name='Left Headphone Mixer Left DAC Switch' on
amixer -c sofessx8336 cset name='Right Headphone Mixer Right DAC Switch' on
amixer -c sofessx8336 cset name='Headphone Switch' on
amixer -c sofessx8336 cset name='Headphone Playback Volume' 3,3
amixer -c sofessx8336 cset name='Headphone Mixer Volume' 11,11
amixer -c sofessx8336 cset name='DAC Playback Volume' 150,150
speaker-test -D plughw:sofessx8336 -c 2 -t wav -l 1
```

If you hear a voice:

1. In **Configure → Audio**, set **Volume type** to *Software*: the hardware volume of
   this codec only has 4 steps. Then set the moOde volume low.
2. Set the DAC volume to its maximum (0 dB), and let moOde control the volume:

   ```bash
   amixer -c sofessx8336 cset name='DAC Playback Volume' 192,192
   ```

3. Keep the change:

   ```bash
   sudo alsactl store sofessx8336
   ```

If it does not help, go back to the saved state:

```bash
sudo alsactl -I -f ~/alsa-before.state restore sofessx8336
```

This output only runs at 48 kHz: other sample rates are converted, so resampling to
88.2 or 96 kHz brings nothing here.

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

## Orange Pi 3 LTS: headphone jack is far too loud and distorted

- **Hardware:** Orange Pi 3 LTS (Allwinner H6, AC200 audio codec), Armbian Trixie.
- **Symptom:** the sound of the 3.5 mm jack is very loud and distorted. It can come back
  after each boot.
- **Cause:** the `Master` volume of this codec amplifies: it goes up to +71 dB, and 0 dB is
  at about 6 %. moOde expects 0 dB at 100 %, and sets this volume to 100 % at startup when
  **Volume type** is *Software* or *CamillaDSP*.
- **Status:** fixed on a real board with the settings below (December 2026). `Master` stays
  at -2.25 dB and the sound is clean with the *Software* volume type. The level after a
  reboot was checked with the *Hardware* type only.

**Take off your headphones** until the last step. Then, in **Configure → Audio**, in this
order:

1. Set the ALSA **Max volume** to **6**. moOde then uses this level instead of 100 %.
2. Set **Volume type** to *Software* or *CamillaDSP*, then **Max MPD volume** to **100** if
   you had lowered it. The volume knob keeps its full range.
3. Set the moOde volume low, play something, and check the card. `Master` must show a level
   close to 0 dB, for example `[-2.25dB]`:

   ```bash
   amixer -c CARD sget Master
   ```

If you need the *Hardware* volume type, for example for a multiroom receiver, set
**Max MPD volume** to **6** as well, then set the volume to 3. The knob only has 6 useful
steps, but the sender cannot push it any higher.

Bluetooth and the multiroom receiver have their own limit: **ALSA maxvol (%)** for
Bluetooth in **Configure → Renderers**, **ALSA max volume** for the receiver in the
Multiroom page. Set them to **6** too before you use them.

**If you change the output device:** moOde remembers **Volume type** and **Max volume** for
each device, but a device used for the first time takes the current **Max volume**. If the
new DAC is very quiet, set it back to **100**. The Bluetooth and multiroom limits are shared
by all devices: if you raise them for another DAC, set them back to **6** before you return
to the 3.5 mm jack.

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

If you still have your swap partition, there is no need to remove it.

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
