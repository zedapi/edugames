import { io } from "socket.io-client";
import QRCode from "qrcode";
import { gsap } from "gsap";
import "./style.css";
import "../js/game-background/index.js";

window.io = io;
window.QRCode = QRCode;
window.__OQ_GSAP__ = gsap;

await import("./script.js");
