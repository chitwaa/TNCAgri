# Real-photo test set for photo diagnosis

`php tests/vision_eval.php` runs every photo here through the same analysis the app uses and writes
`tests/vision_eval_results.md` (top-1 and top-3 accuracy, false alarms on healthy leaves, confidence calibration).

## Adding photos

One folder per problem, named after the pest knowledge base entry with dashes, plus `healthy`:

```
photos/
  late-blight/      tomato or potato leaves with late blight
  early-blight/
  grey-leaf-spot/   maize
  fall-armyworm/    maize whorl damage or larvae
  aphids/
  red-spider-mite/
  healthy/          clean leaves (should get no suggestion)
```

- JPEG, under 3 MB each. Close, sharp, daylight photos of one leaf or one affected part, as the app asks for.
- Optional `crop.txt` in a folder with the crop name (for example `Potatoes`); otherwise the first crop the knowledge base
  lists for that problem is used.
- Aim for 5 to 10 photos per problem. Your own field photos are the most honest test; if you use a public dataset,
  check its licence and say in the report where the photos came from. Lab photos on plain backgrounds are easier than
  real field photos, so say which kind you used.

The photos themselves are not committed (see `.gitignore`); the results file is.
