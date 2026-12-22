# I2S DAC on Armbian (Allwinner H3): PCM5102A on an Orange Pi PC / PC Plus

> **This is a worked example, not a ready-made config.** The wiring, the overlay and
> its values (`mclk-fs`, codec `compatible`, pin group) fit only this exact hardware: an
> Orange Pi PC Plus (H3), a 6-pin PCM5102A board and the Armbian `current` kernel listed
> below. For another board, SoC, DAC or kernel, adapt each step: check your header
> pinout, your DAC's datasheet and control bus, and your kernel's I2S driver and codec
> options. Use the dry run in step 4 before rebooting.

On a Raspberry Pi, moOde enables an I2S DAC from **Configure > Audio > I2S device**,
which writes a `dtoverlay=` line to `config.txt`. moode-nopi hides that section on
non-Pi boards, because there is no `config.txt` there. On Armbian you enable the I2S
controller once at the OS level with a **device-tree overlay**. After that the DAC is
an ordinary ALSA card, and you select it as the output device in moOde like a USB DAC.

This guide covers the common 6-pin **PCM5102A** board (pins `BCK DATA LRCK GND GND VCC`;
SCK and the FMT/XSMT/FLT/DEMP pins are already strapped on the board). It was checked
on an Orange Pi PC Plus running Armbian Trixie, kernel `6.18.35-current-sunxi`, playing
through moOde (MPD, software volume). On this board it plays up to 88.2 kHz at
32 bits, not above: see the BCK limit in step 5.

## 1. Wiring

The H3 exposes I2S0 (`PCM0`) on the 40-pin header. The SoC drives the clocks, and the
DAC only receives.

| DAC pin | Header pin | H3 signal                |
|---------|-----------:|--------------------------|
| VCC     | 2          | 5V                       |
| GND     | 6          | GND                      |
| GND     | 30         | GND                      |
| BCK     | 27         | PA19 `PCM0_CLK` (BCLK)   |
| LRCK    | 28         | PA18 `PCM0_SYNC` (LRCK)  |
| DATA    | 37         | PA20 `PCM0_DOUT`         |

Wire it with the board powered off. Keep a ground on pin 6, next to the 5V pin: with
the module's grounds moved to pins 25 and 30 instead, a light crackle came out of the
speakers, even at idle. Pin 26 (PA21, `PCM0_DIN`) is the capture input:
a DAC doesn't use it, but the overlay still claims it as part of the `i2s0` pin group.

## 2. Check that the kernel has what it needs

```bash
grep -E 'CONFIG_SND_SUN4I_I2S=|CONFIG_SND_SIMPLE_CARD=|CONFIG_SND_SOC_PCM5102A=' /boot/config-$(uname -r)
ls /proc/device-tree/__symbols__/ | grep -x -e i2s0 -e i2s0_pins
```

You need `sun4i-i2s` and `simple-card` (built in or `=m`), the `pcm5102a` codec, and the
`i2s0` / `i2s0_pins` symbols. Armbian `current` kernels have all of them. Armbian ships
no I2S overlay for the H3, so you install one as a **user overlay**.

## 3. The overlay

Save this as `sun8i-h3-i2s0-pcm5102a.dts`:

```dts
/dts-v1/;
/plugin/;

/ {
	compatible = "allwinner,sun8i-h3";

	fragment@0 {
		target-path = "/";
		__overlay__ {
			pcm5102a: pcm5102a-codec {
				#sound-dai-cells = <0>;
				compatible = "ti,pcm5102a";
				status = "okay";
			};

			sound-i2s0 {
				compatible = "simple-audio-card";
				simple-audio-card,name = "PCM5102A";
				simple-audio-card,format = "i2s";
				simple-audio-card,mclk-fs = <128>;
				status = "okay";

				simple-audio-card,cpu {
					sound-dai = <&i2s0>;
				};

				simple-audio-card,codec {
					sound-dai = <&pcm5102a>;
				};
			};
		};
	};

	fragment@1 {
		target = <&i2s0>;
		__overlay__ {
			pinctrl-names = "default";
			pinctrl-0 = <&i2s0_pins>;
			status = "okay";
		};
	};
};
```

You must keep `mclk-fs = <128>`, for two reasons:

- **Without it, nothing plays.** The `sun4i-i2s` driver divides the MCLK frequency by the
  sample rate and refuses playback ("Unsupported oversample rate") when MCLK is 0.
- **256 breaks the top rates.** With 256, the MCLK at 176.4 and 192 kHz exceeds the H3
  module clock (22.5792 / 24.576 MHz), and those rates fail. 128 keeps every rate up
  to 192 kHz inside the divider table.

The H3 doesn't output MCLK on the header, and the PCM5102A doesn't need it: its
internal PLL derives its clock from BCK.

## 4. Install and enable it

```bash
# compile (dtc comes with the device-tree-compiler package)
dtc -@ -q -I dts -O dtb -o sun8i-h3-i2s0-pcm5102a.dtbo sun8i-h3-i2s0-pcm5102a.dts

# optional: dry-run it against your board's DTB, without touching the boot
fdtoverlay -i /boot/dtb/sun8i-h3-orangepi-pc-plus.dtb -o /tmp/merged.dtb sun8i-h3-i2s0-pcm5102a.dtbo && echo OK

# install
sudo cp -a /boot/armbianEnv.txt /boot/armbianEnv.txt.bak
sudo install -m644 sun8i-h3-i2s0-pcm5102a.dtbo /boot/overlay-user/
echo 'user_overlays=sun8i-h3-i2s0-pcm5102a' | sudo tee -a /boot/armbianEnv.txt
sudo reboot
```

If `armbianEnv.txt` already has a `user_overlays=` line, append the name to that line,
separated by a space, instead of adding a second line. If the overlay ever fails to
apply, U-Boot prints `Error applying DT overlays, restoring original DT` and the board
boots as before.

## 5. Verify

```bash
aplay -l | grep PCM5102A
# card 1: PCM5102A [PCM5102A], device 0: 1c22000.i2s-pcm5102a-hifi pcm5102a-hifi-0 [...]

sudo cat /sys/kernel/debug/pinctrl/1c20800.pinctrl/pinmux-pins | grep -E 'pin (18|19|20|21) '
# pin 18 (PA18): 1c22000.i2s ... function i2s0 group PA18   (same for 19, 20, 21)
```

To check every rate without making any sound, play digital silence (replace `1` with
your card number):

```bash
for f in S16_LE S24_LE S32_LE; do for r in 44100 48000 88200 96000 176400 192000; do
  head -c 200000 /dev/zero | aplay -q -D hw:1,0 -t raw -c 2 -f $f -r $r && echo "OK $f $r"
done; done
```

On the reference board, all 18 combinations pass. **Silence only proves that the
driver accepts the rate, not that the DAC plays it.** Check by ear with a quiet test
tone: 1 kHz at -40 dBFS, 4 s per rate. Pause playback in moOde first so that the card
is free, and set your amplifier to a normal listening level:

```bash
for r in 44100 48000 88200 96000 176400 192000; do
  python3 -c "import math,struct,sys;A=int(0.01*2**31);sys.stdout.buffer.write(b''.join(struct.pack('<ii',v,v) for v in (int(A*math.sin(2*math.pi*1000*i/$r)) for i in range(4*$r))))" \
    | aplay -q -D hw:1,0 -t raw -c 2 -f S32_LE -r $r && echo "played $r"; sleep 2
done
```

**Watch the BCK limit.** BCK = sample rate × 64 at 32 bits (× 32 at 16 bits). On the
reference board, sound stops once BCK goes above about 6 MHz, while ALSA and moOde
report no error at all:

| Format              | BCK      | Sound  |
|---------------------|---------:|--------|
| 32 bits, 88.2 kHz   | 5.64 MHz | yes    |
| 16 bits, 96 kHz     | 3.07 MHz | yes    |
| 32 bits, 96 kHz     | 6.14 MHz | silent |
| 16 bits, 192 kHz    | 6.14 MHz | silent |

The limit follows BCK, not the sample rate or the clock family. It is not the
wiring and not the DAC: three different wirings, and a stronger pin drive
(`drive-strength = <40>` on `i2s0_pins`, 20 mA by default), gave the same result,
while the same DAC board on the same wires plays every rate up to 192 kHz on a
Raspberry Pi. The limit is on the H3 side, and its exact cause is not known. Until
your board passes the test tone at a rate, keep the output at or below the last
rate you heard: in moOde, set MPD's resampling (or the source material) to 88.2 kHz
or lower.

**Card numbers shift.** The new card takes a number before the HDMI card: here HDMI
moved from card 1 to card 2. If moOde was using a card whose number changed, select
the output again (next step).

## 6. Select it in moOde

1. **Configure > Audio > Output device**: choose **PCM5102A**, then save.
2. **The PCM5102A has no hardware volume control.** Set **MPD volume type** to
   **Software**, or **CamillaDSP** if you use it. Otherwise the volume knob reads 0.
3. **Start at low volume.** With no hardware attenuation, the DAC outputs full scale,
   so set the knob to 10–20 % before the first track.

The **I2S device** section of Configure > Audio stays hidden on non-Pi boards. That
is expected: on Armbian the overlay replaces it.

## Rollback

```bash
sudo cp -a /boot/armbianEnv.txt.bak /boot/armbianEnv.txt   # or delete the user_overlays line
sudo reboot
```

Then select the previous output device again in Configure > Audio.

## Other H3 boards and other DACs

- **Other H3 boards** (Orange Pi One, Lite, PC, NanoPi…): the overlay is identical.
  Only the header pin numbers may differ, so look up PA18 / PA19 / PA20 in your
  board's pinout. For the dry run, use your board's DTB (`cat /proc/device-tree/model`,
  then pick the matching file in `/boot/dtb/`).
- **Other DACs with no control bus** (for example MAX98357A): change `compatible` in the
  codec node (`"maxim,max98357a"`), and check that the matching `CONFIG_SND_SOC_*`
  codec option exists in your kernel. An ES9023 needs an MCLK, and
  the H3 doesn't output one on the header.
- **DACs controlled over I2C** (PCM5122 / HiFiBerry DAC+…): you need a different overlay,
  which enables `i2c0` and declares the codec on that bus (`ti,pcm5122`, `reg = <0x4d>`).
  This guide doesn't cover it.
