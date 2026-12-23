# --- file: marstek/control.py ---
"""B2b/B5 Modbus force-charge apply/revert (B2a-proven register path).

B2j: apply_hold uses the BE90-proven AC-idle write (RS485 enable, setpoints 0, 42010=0).
"""
from __future__ import annotations

from typing import Optional

from marstek import registers
from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError

# Product charge rate bounds (B5: ±500 steps; B2b default 2000).
FORCE_CHARGE_W_DEFAULT = 2000
FORCE_CHARGE_W_MIN = 500
FORCE_CHARGE_W_MAX = 2500
FORCE_CHARGE_W_STEP = 500
FORCE_CHARGE_W = FORCE_CHARGE_W_DEFAULT  # back-compat alias
GOAL_SOC_MIN = 40.0
GOAL_SOC_MAX = 95.0


def normalize_charge_w(watts: Optional[int]) -> int:
    """Clamp to 500..2500 and snap to nearest 500 W step."""
    if watts is None:
        return FORCE_CHARGE_W_DEFAULT
    try:
        raw = int(watts)
    except (TypeError, ValueError):
        return FORCE_CHARGE_W_DEFAULT
    stepped = int(round(float(raw) / float(FORCE_CHARGE_W_STEP)) * FORCE_CHARGE_W_STEP)
    return max(FORCE_CHARGE_W_MIN, min(FORCE_CHARGE_W_MAX, stepped))


def validate_charge_w(watts: int) -> Optional[str]:
    """Return error message or None if watts is an allowed step."""
    w = int(watts)
    if w < FORCE_CHARGE_W_MIN or w > FORCE_CHARGE_W_MAX:
        return f"Charge power must be between {FORCE_CHARGE_W_MIN} and {FORCE_CHARGE_W_MAX} W."
    if w % FORCE_CHARGE_W_STEP != 0:
        return f"Charge power must be a multiple of {FORCE_CHARGE_W_STEP} W."
    return None


def apply_force_charge(client: ModbusTcpClient, watts: int = FORCE_CHARGE_W_DEFAULT) -> None:
    """RS485 enable + charge setpoint + force mode charge."""
    w = normalize_charge_w(watts)
    client.write_single_register(registers.REG_RS485_CONTROL, registers.RS485_ENABLE)
    client.write_single_register(registers.REG_FORCE_CHARGE_W, w)
    client.write_single_register(registers.REG_FORCE_MODE, registers.FORCE_MODE_CHARGE)


def apply_hold(client: ModbusTcpClient) -> None:
    """B2j Hold: RS485 enable, both setpoints 0, force mode stop. RS485 stays enabled."""
    client.write_single_register(registers.REG_RS485_CONTROL, registers.RS485_ENABLE)
    client.write_single_register(registers.REG_FORCE_CHARGE_W, 0)
    client.write_single_register(registers.REG_FORCE_DISCHARGE_W, 0)
    client.write_single_register(registers.REG_FORCE_MODE, registers.FORCE_MODE_STOP)


def revert_self_consumption(client: ModbusTcpClient) -> None:
    """Stop force-charge and return to native Self Consumption."""
    client.write_single_register(registers.REG_FORCE_MODE, registers.FORCE_MODE_STOP)
    client.write_single_register(registers.REG_FORCE_CHARGE_W, 0)
    client.write_single_register(registers.REG_FORCE_DISCHARGE_W, 0)
    client.write_single_register(registers.REG_RS485_CONTROL, registers.RS485_DISABLE)
    try:
        client.write_single_register(registers.REG_WORK_MODE, 1)
    except ModbusTcpError:
        # Work-mode write is best-effort; RS485 disable is the critical clear.
        pass


def validate_goal_soc(goal: float, current_soc: Optional[float]) -> Optional[str]:
    """Return error message or None if goal is acceptable for Start."""
    if goal < GOAL_SOC_MIN or goal > GOAL_SOC_MAX:
        return f"Goal SOC must be between {GOAL_SOC_MIN:g}% and {GOAL_SOC_MAX:g}%."
    if current_soc is None:
        return "Current SOC unknown; wait for a live sample."
    if goal < float(current_soc):
        return "Goal SOC is below current SOC."
    return None


def format_endurance_hhmm(total_minutes: Optional[int]) -> Optional[str]:
    """Format non-negative minutes as HH:MM (hours may exceed 24)."""
    if total_minutes is None:
        return None
    mins = max(0, int(total_minutes))
    hours = mins // 60
    rem = mins % 60
    return f"{hours:02d}:{rem:02d}"
