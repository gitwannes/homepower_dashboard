# --- file: marstek/registers.py ---
"""Provisional Venus E 3.0 Modbus holding-register map (B1 observe).

Sources used for the stub (verify on live unit after firmware upgrade - Q6.4):
- evcc marstek-venus-e Gen 3 template
- community Venus E Gen 3 maps (Modbus Connect / schauveau notes)

L6 product sign: charge = positive (+), discharge = negative (-).
Device AC power at REG_AC_POWER_W is commonly reported as positive = discharge;
apply DEVICE_AC_POWER_TO_L6 when storing.

Update this file as soon as the Venus unit arrives; do not put addresses in Settings.
"""
from __future__ import annotations

from typing import Dict, Optional, Tuple

# Holding-register addresses (0-based as used by Modbus PDU).
# Gen 3 provisional map:
REG_BATTERY_POWER_W = 30001  # int16 W (device sign undocumented; prefer AC for L6)
REG_AC_POWER_W = 30006  # int16 W; often + = discharge
REG_BATT_V = 30100  # uint16, scale 0.01 V
REG_TOTAL_CHG_KWH = 33000  # uint32, scale 0.01 kWh (2 regs)
REG_TOTAL_DIS_KWH = 33002  # uint32/int32, scale 0.01 kWh (2 regs)
REG_SOC_PCT = 34002  # uint16, scale 0.1 %
REG_CYCLES = 34003  # uint16
REG_CELL_MIN_V = 34018  # first of 16 cells, int16 scale 0.001 V (min/max derived)
REG_CELL_COUNT = 16
REG_WORK_MODE = 42000  # writable region; read for status when available
REG_INV_STATE = 32101  # provisional / may be unused on some FW

# Fault code: no single agreed holding register yet; leave None until probe.
REG_FAULT_CODE: Optional[int] = None

# Scale factors applied after integer decode.
SCALE_SOC = 0.1
SCALE_BATT_V = 0.01
SCALE_ENERGY_KWH = 0.01
SCALE_CELL_V = 0.001

# Multiply device AC watts by this to get L6 (charge +, discharge -).
# Gen 3 / evcc: positive AC often means discharge -> negate.
DEVICE_AC_POWER_TO_L6 = -1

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


def decode_fault(code: Optional[int]) -> str:
    """Human label for a raw fault code; empty when none."""
    if code is None or code == 0:
        return ""
    if code in FAULT_LABELS:
        return FAULT_LABELS[code]
    return f"Fault code {code}"


def ac_power_to_l6(device_w: int) -> int:
    """Map device AC watts to L6 signed battery power."""
    return int(device_w) * DEVICE_AC_POWER_TO_L6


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


# Contiguous read plan: (start_addr, count) chunks to minimize TCP round-trips.
READ_CHUNKS: Tuple[Tuple[int, int], ...] = (
    (30001, 6),  # batt power .. AC power
    (30100, 2),  # V, I
    (33000, 4),  # total chg/dis (2+2)
    (34002, 2),  # SOC, cycles
    (34018, 16),  # cell voltages
)
