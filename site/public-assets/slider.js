// Old/new slider on comparison pages: the range input moves the edge of the
// old image, which is drawn over the new one.
document.querySelectorAll('.vr-slider').forEach((slider) => {
  const range = slider.querySelector('.vr-slider__range');
  const update = () => slider.style.setProperty('--vr-pos', `${range.value}%`);
  range.addEventListener('input', update);
  update();
});
