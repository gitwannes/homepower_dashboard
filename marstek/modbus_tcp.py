# --- file: marstek/modbus_tcp.py ---
"""Minimal Modbus TCP client (FC3 read; FC6/FC16 write holding). No pip deps."""
from __future__ import annotations

import socket
import struct
from typing import List, Optional, Sequence


class ModbusTcpError(Exception):
    """Modbus TCP I/O or protocol failure."""


class ModbusTcpClient:
    """Blocking Modbus TCP session for one unit id."""

    def __init__(self, host: str, port: int = 502, unit_id: int = 1, timeout_s: float = 3.0) -> None:
        self.host = (host or "").strip()
        self.port = int(port)
        self.unit_id = int(unit_id) & 0xFF
        self.timeout_s = float(timeout_s)
        self._sock: Optional[socket.socket] = None
        self._txn = 1

    def connect(self) -> None:
        self.close()
        sock = socket.create_connection((self.host, self.port), timeout=self.timeout_s)
        sock.settimeout(self.timeout_s)
        self._sock = sock

    def close(self) -> None:
        if self._sock is not None:
            try:
                self._sock.close()
            except OSError:
                pass
            self._sock = None

    def __enter__(self) -> "ModbusTcpClient":
        self.connect()
        return self

    def __exit__(self, *args: object) -> None:
        self.close()

    def read_holding_registers(self, address: int, count: int) -> List[int]:
        """Read `count` holding registers starting at `address` (0-based)."""
        if count < 1 or count > 125:
            raise ModbusTcpError(f"Invalid register count: {count}")
        body = self._transact(
            struct.pack(">BBHH", self.unit_id, 0x03, int(address) & 0xFFFF, int(count) & 0xFFFF)
        )
        fc = body[0]
        if fc & 0x80:
            exc = body[1] if len(body) > 1 else 0
            raise ModbusTcpError(f"Modbus exception FC={fc:#x} code={exc}")
        if fc != 0x03 or len(body) < 2:
            raise ModbusTcpError(f"Unexpected PDU FC={fc:#x}")
        byte_count = body[1]
        data = body[2 : 2 + byte_count]
        if len(data) != byte_count or byte_count != count * 2:
            raise ModbusTcpError("Register payload length mismatch.")
        regs: List[int] = []
        for i in range(0, len(data), 2):
            regs.append(struct.unpack(">H", data[i : i + 2])[0])
        return regs

    def write_single_register(self, address: int, value: int) -> None:
        """FC6: write one holding register (0-based address)."""
        addr = int(address) & 0xFFFF
        val = int(value) & 0xFFFF
        body = self._transact(struct.pack(">BBHH", self.unit_id, 0x06, addr, val))
        fc = body[0]
        if fc & 0x80:
            exc = body[1] if len(body) > 1 else 0
            raise ModbusTcpError(f"Modbus exception FC={fc:#x} code={exc}")
        if fc != 0x06 or len(body) < 5:
            raise ModbusTcpError(f"Unexpected PDU FC={fc:#x}")
        echo_addr, echo_val = struct.unpack(">HH", body[1:5])
        if echo_addr != addr or echo_val != val:
            raise ModbusTcpError(
                f"FC6 echo mismatch addr={echo_addr} val={echo_val} expected {addr}/{val}"
            )

    def write_registers(self, address: int, values: Sequence[int]) -> None:
        """FC16: write one or more holding registers (0-based start address)."""
        vals = [int(v) & 0xFFFF for v in values]
        count = len(vals)
        if count < 1 or count > 123:
            raise ModbusTcpError(f"Invalid write count: {count}")
        addr = int(address) & 0xFFFF
        byte_count = count * 2
        pdu = struct.pack(">BBHHB", self.unit_id, 0x10, addr, count, byte_count)
        for v in vals:
            pdu += struct.pack(">H", v)
        body = self._transact(pdu)
        fc = body[0]
        if fc & 0x80:
            exc = body[1] if len(body) > 1 else 0
            raise ModbusTcpError(f"Modbus exception FC={fc:#x} code={exc}")
        if fc != 0x10 or len(body) < 5:
            raise ModbusTcpError(f"Unexpected PDU FC={fc:#x}")
        echo_addr, echo_count = struct.unpack(">HH", body[1:5])
        if echo_addr != addr or echo_count != count:
            raise ModbusTcpError(
                f"FC16 echo mismatch addr={echo_addr} count={echo_count} expected {addr}/{count}"
            )

    def _transact(self, pdu: bytes) -> bytes:
        """Send MBAP+PDU; return PDU body (unit id already consumed from MBAP)."""
        if self._sock is None:
            raise ModbusTcpError("Not connected.")
        txn = self._txn & 0xFFFF
        self._txn = (self._txn + 1) & 0xFFFF
        mbap = struct.pack(">HHH", txn, 0, len(pdu))
        try:
            self._sock.sendall(mbap + pdu)
            hdr = self._recv_exact(7)
            r_txn, r_proto, r_len, r_unit = struct.unpack(">HHHB", hdr)
            if r_proto != 0 or r_unit != self.unit_id:
                raise ModbusTcpError("Bad MBAP header.")
            if r_len < 1 or r_len > 260:
                raise ModbusTcpError(f"Bad MBAP length: {r_len}")
            body = self._recv_exact(r_len - 1)
        except ModbusTcpError:
            raise
        except (TimeoutError, socket.timeout, OSError) as exc:
            # Half-open socket after timeout; caller should reconnect.
            try:
                self.close()
            except Exception:
                pass
            raise ModbusTcpError(f"Modbus I/O timed out or failed: {exc}") from exc
        if not body:
            raise ModbusTcpError("Empty PDU.")
        # Some gateways rewrite txn; ignore mismatch.
        _ = r_txn
        return body

    def _recv_exact(self, n: int) -> bytes:
        assert self._sock is not None
        buf = b""
        while len(buf) < n:
            chunk = self._sock.recv(n - len(buf))
            if not chunk:
                raise ModbusTcpError("Connection closed.")
            buf += chunk
        return buf
