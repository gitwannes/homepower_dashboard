# --- file: marstek/registers.py ---
"""Provisional Venus E 3.0 Modbus holding-register map (B1 / B1c observe).

Sources (verify on live unit - Q6.4):
- evcc marstek-venus-e Gen 3 template
- community Venus E Gen 3 / HA Modbus TCP maps (fonske, Modbus Connect)

L6 product sign: charge = positive (+), discharge = negative (-).
Device AC power at REG_AC_POWER_W is commonly reported as positive = discharge;
apply DEVICE_AC_POWER_TO_L6 when storing.

Update this file as soon as hardware probe confirms addresses; do not put them in Settings.
"""
from __future__ import annotations

from typing import Dict, Optional, Tuple

# Holding-register addresses (0-based as used by Modbus PDU).
REG_BATTERY_POWER_W = 30001  # int16 W (device sign undocumented; prefer AC for L6)
REG_AC_POWER_W = 30006  # int16 W; often + = discharge (Gen 3)
REG_BATT_V = 30100  # uint16, scale 0.01 V
REG_BATT_I = 30101  # int16, scale 0.01 A
REG_INV_STATE = 32101  # provisional / may be unused on some FW
REG_CAPACITY_KWH = 32105  # uint16, scale 0.001 kWh (pack nominal)
REG_TOTAL_CHG_KWH = 33000  # uint32, scale 0.01 kWh (2 regs)
REG_TOTAL_DIS_KWH = 33002  # uint32, scale 0.01 kWh (2 regs)
REG_DAILY_CHG_KWH = 33004  # uint32, scale 0.01 kWh (2 regs)
REG_DAILY_DIS_KWH = 33006  # uint32, scale 0.01 kWh (2 regs)
REG_MONTHLY_CHG_KWH = 33008  # uint32, scale 0.01 kWh (2 regs)
REG_MONTHLY_DIS_KWH = 33010  # uint32, scale 0.01 kWh (2 regs)
REG_SOC_PCT = 34002  # uint16, scale 0.1 %
REG_CYCLES = 34003  # uint16
REG_CELL_MIN_V = 34018  # first of 16 cells, int16 scale 0.001 V (min/max derived)
REG_CELL_COUNT = 16
# Control block - LIVE LOCK be90 / Venus @ 10.32.251.43 unit=1 (B2a probe 2026-12-06).
# Proven: 42000 enable + 42020 setpoint + 42010=charge -> Battery W ~setpoint;
# revert 42010=0, setpoints 0, 42000 disable, 43000=1 -> Self Consumption.
# Prefer RS485 force path. Avoid driving 43000 while RS485 force is active
# (community: the two views of mode cancel each other).
REG_RS485_CONTROL = 42000  # 0x55AA enable / 0x55BB disable
RS485_ENABLE = 0x55AA  # 21930
RS485_DISABLE = 0x55BB  # 21947
REG_FORCE_MODE = 42010  # 0=stop/standby, 1=charge, 2=discharge
FORCE_MODE_STOP = 0
FORCE_MODE_CHARGE = 1
FORCE_MODE_DISCHARGE = 2
REG_FORCE_TARGET_SOC = 42011  # device-side target SOC (read in probe; write not required for B2a/B2b)
REG_FORCE_CHARGE_W = 42020  # 0-2500 W forced charge setpoint (live: 500 / 2000 OK)
REG_FORCE_DISCHARGE_W = 42021  # 0-2500 W forced discharge setpoint (cleared on revert)
REG_WORK_MODE = 43000  # 0=manual, 1=self consumption, 2=AI (revert sets 1)

# Fault code: no single agreed holding register yet; leave None until probe.
REG_FAULT_CODE: Optional[int] = None

# Scale factors applied after integer decode.
SCALE_SOC = 0.1
SCALE_BATT_V = 0.01
SCALE_BATT_I = 0.01
SCALE_ENERGY_KWH = 0.01
SCALE_CAPACITY_KWH = 0.001
SCALE_CELL_V = 0.001

# Multiply device AC watts by this to get L6 (charge +, discharge -).
DEVICE_AC_POWER_TO_L6 = -1

# Deadband: |Battery W L6| <= this value is classified as Hold (B1c).
# Classification threshold only, not a measurement accuracy.
# Also suppresses the usable-SOC %/h rate while in Hold (B5).
HOLD_DEADBAND_W = 50

# Pack defaults when REG_CAPACITY_KWH is missing or implausible.
PACK_CAPACITY_FALLBACK_KWH = 5.12
PACK_CAPACITY_MIN_KWH = 1.0
PACK_CAPACITY_MAX_KWH = 30.0
SOC_FLOOR_PCT = 12.0  # Venus E hardware / app backup reserve

# Known fault codes for /marstek status decoding (manual / app codes).
FAULT_LABELS: Dict[int, str] = {
    0x5D2: "CT / P1 meter connection abnormality",
    0x5C8: "Home network abnormal",
    0x5C9: "Home network abnormal",
    0x5CA: "Home network abnormal",
    0x5CB: "Home network abnormal",
    0x559: "Low temperature limit",
    0x400: "Overheat",
    0x530: "Over-temperature limit",
    0x558: "Over-temperature limit",
    0x440: "Grid overvoltage",
    0x441: "Grid overvoltage",
    0x560: "Low battery",
}

WORK_MODE_LABELS: Dict[int, str] = {
    0: "Manual",
    1: "Self consumption",
    2: "AI",
}


def decode_fault(code: Optional[int]) -> str:
    """Human label for a raw fault code; empty when none."""
    if code is None or code == 0:
        return ""
    if code in FAULT_LABELS:
        return FAULT_LABELS[code]
    return f"Fault code {code}"


def decode_work_mode(raw: Optional[int]) -> str:
    """Label for REG_WORK_MODE; empty when unknown."""
    if raw is None:
        return ""
    if raw in WORK_MODE_LABELS:
        return WORK_MODE_LABELS[raw]
    return f"Mode {raw}"


def ac_power_to_l6(device_w: int) -> int:
    """Map device AC watts to L6 signed battery power."""
    return int(device_w) * DEVICE_AC_POWER_TO_L6


def power_state_l6(ac_power_w: Optional[float], deadband_w: int = HOLD_DEADBAND_W) -> str:
    """Charge / Discharge / Hold from L6 watts and deadband."""
    if ac_power_w is None:
        return "Unknown"
    w = float(ac_power_w)
    db = abs(int(deadband_w))
    if w > db:
        return "Charge"
    if w < -db:
        return "Discharge"
    return "Hold"


def normalize_capacity_kwh(raw_kwh: Optional[float]) -> Tuple[float, str]:
    """Return (capacity_kwh, source_label). Fallback when register missing/bogus."""
    if raw_kwh is not None and PACK_CAPACITY_MIN_KWH <= float(raw_kwh) <= PACK_CAPACITY_MAX_KWH:
        return float(raw_kwh), "modbus_32105"
    return float(PACK_CAPACITY_FALLBACK_KWH), "fallback_5.12"


def pack_energy_from_soc(
    soc_pct: Optional[float], capacity_kwh: float, floor_pct: float = SOC_FLOOR_PCT
) -> Dict[str, Optional[float]]:
    """Derive remaining / usable / headroom kWh from SOC and pack capacity."""
    if soc_pct is None:
        return {
            "remaining_kwh": None,
            "usable_kwh": None,
            "usable_pct": None,
            "headroom_kwh": None,
        }
    soc = max(0.0, min(100.0, float(soc_pct)))
    cap = float(capacity_kwh)
    remaining = round(cap * soc / 100.0, 3)
    floor = max(0.0, min(100.0, float(floor_pct)))
    span = max(0.0, 100.0 - floor)
    usable_pct = None if span <= 0 else round(max(0.0, (soc - floor) / span * 100.0), 1)
    usable_kwh = None if span <= 0 else round(cap * max(0.0, soc - floor) / 100.0, 3)
    headroom = round(cap * max(0.0, 100.0 - soc) / 100.0, 3)
    return {
        "remaining_kwh": remaining,
        "usable_kwh": usable_kwh,
        "usable_pct": usable_pct,
        "headroom_kwh": headroom,
    }


def usable_span_kwh(capacity_kwh: float, floor_pct: float = SOC_FLOOR_PCT) -> float:
    """kWh between floor SOC and 100% (B5 %/h denominator)."""
    floor = max(0.0, min(100.0, float(floor_pct)))
    return max(0.0, float(capacity_kwh) * (100.0 - floor) / 100.0)


def soc_rate_pct_per_h(
    ac_power_w_l6: Optional[float],
    capacity_kwh: Optional[float],
    floor_pct: float = SOC_FLOOR_PCT,
    deadband_w: float = HOLD_DEADBAND_W,
) -> Optional[float]:
    """
    Usable-SOC % per hour from live Battery W L6 (B5).
    + charge / - discharge. None when Hold or inputs missing.
    """
    if ac_power_w_l6 is None or capacity_kwh is None:
        return None
    w = float(ac_power_w_l6)
    if abs(w) <= float(deadband_w):
        return None
    span = usable_span_kwh(float(capacity_kwh), floor_pct)
    if span <= 0.0:
        return None
    # % of usable span per hour = W / (span_kWh * 1000) * 100
    return round((w / (span * 1000.0)) * 100.0, 1)


def max_discharge_endurance_minutes(
    usable_kwh: Optional[float], max_discharge_w: float = 2500.0
) -> Optional[int]:
    """Minutes of usable energy at constant max discharge W (B5)."""
    if usable_kwh is None:
        return None
    kw = float(max_discharge_w) / 1000.0
    if kw <= 0.0:
        return None
    u = max(0.0, float(usable_kwh))
    return int(round((u / kw) * 60.0))


def decode_u16(raw: int) -> int:
    return raw & 0xFFFF


def decode_i16(raw: int) -> int:
    v = raw & 0xFFFF
    return v - 0x10000 if v >= 0x8000 else v


def decode_u32(hi: int, lo: int) -> int:
    return ((hi & 0xFFFF) << 16) | (lo & 0xFFFF)


def decode_i32(hi: int, lo: int) -> int:
    u = decode_u32(hi, lo)
    return u - 0x100000000 if u >= 0x80000000 else u


# Contiguous read plan: (start_addr, count, required).
# required=False chunks soft-fail so optional map gaps do not kill the sample.
READ_CHUNKS: Tuple[Tuple[int, int, bool], ...] = (
    (30001, 6, True),  # batt power .. AC power
    (30100, 2, False),  # V, I (soft: some FW maps differ)
    (32101, 1, False),  # inv_state provisional
    (32105, 1, False),  # pack capacity
    (33000, 12, False),  # lifetime + daily + monthly chg/dis (6 x u32)
    (34002, 2, True),  # SOC, cycles
    (34018, 16, False),  # cell voltages
    (42000, 1, False),  # RS485 control raw
    (43000, 1, False),  # user work mode
)

# B2a probe: observe chunks + small soft control reads (avoid one fat 22-reg read;
# some Venus/gateway combos time out or truncate large FC3 spans).
PROBE_READ_CHUNKS: Tuple[Tuple[int, int, bool], ...] = tuple(
    c for c in READ_CHUNKS if c[0] != REG_RS485_CONTROL
) + (
    (REG_RS485_CONTROL, 1, False),
    (REG_FORCE_MODE, 2, False),  # 42010 mode + 42011 target SOC
    (REG_FORCE_CHARGE_W, 2, False),  # 42020 / 42021
)
