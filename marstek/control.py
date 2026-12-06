# --- file: marstek/control.py ---
"""B2b Modbus force-charge apply/revert (B2a-proven register path)."""
from __future__ import annotations

from typing import Optional

from marstek import registers
from marstek.modbus_tcp import ModbusTcpClient, ModbusTcpError

# Product charge rate (B2b.2 / B2b.6).
FORCE_CHARGE_W = 2000
GOAL_SOC_MIN = 40.0
GOAL_SOC_MAX = 95.0


def apply_force_charge(client: ModbusTcpClient, watts: int = FORCE_CHARGE_W) -> None:
    """RS485 enable + charge setpoint + force mode charge."""
    w = max(0, min(2500, int(watts)))
    client.write_single_register(registers.REG_RS485_CONTROL, registers.RS485_ENABLE)
    client.write_single_register(registers.REG_FORCE_CHARGE_W, w)
    client.write_single_register(registers.REG_FORCE_MODE, registers.FORCE_MODE_CHARGE)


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
