import { io } from "socket.io-client";
import QRCode from "qrcode";
import jsQR from "jsqr";
import { resolveDisplayedWinner } from "./winner-display.js";
import "../css/materials.css";
import "./style.css";
import "./broadcast.css";

window.io = io;
window.QRCode = QRCode;
window.jsQR = jsQR;
window.resolveGameOnlineWinner = resolveDisplayedWinner;

await import("./script.js");
