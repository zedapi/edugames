const start = () => {
  const root = document.documentElement;
  if (!root) {
    setTimeout(start, 0);
    return;
  }
  const canvas = document.createElement("canvas");
  canvas.width = 1920;
  canvas.height = 16;
  canvas.style.cssText = "position:fixed;left:0;top:1064px;width:1920px;height:16px;z-index:2147483647";
  const context = canvas.getContext("2d");
  const paint = () => {
    if (canvas.parentNode !== root) root.append(canvas);
    const beat = Number(root.dataset.liveBeat) || 0;
    const scene = beat ? Number(root.dataset.liveScene) || 0 : 0;
    drawFrameCode(context, encodeFrameCode({ generation: LIVE_STRIP.generation, tick: beat % 2 ** 32, scene, revision: LIVE_STRIP.choice }));
    requestAnimationFrame(paint);
  };
  paint();
};
start();
