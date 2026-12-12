# ITK Aarhus design system

Copied from [itk-dev/itkaarhus-design-system](https://github.com/itk-dev/itkaarhus-design-system)
**0.7.0** (`assets/`), MIT licensed (see `LICENSE`). Only the files the
overview uses are copied; don't edit them here.

To update, copy the same files from a newer release and change the version
above:

```sh
version=0.8.0
base=https://raw.githubusercontent.com/itk-dev/itkaarhus-design-system/$version
for file in assets/tokens.css assets/components.css assets/logos/aak-emblem.svg assets/logos/aak-emblem-hvid.svg LICENSE; do
  curl -fsSL "$base/$file" -o "site/public-assets/design-system/${file#assets/}"
done
```
